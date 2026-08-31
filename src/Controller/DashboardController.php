<?php

namespace App\Controller;

use App\Entity\ImportSession;
use App\Repository\ImportSessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/dashboard')]
class DashboardController extends AbstractController
{
    private string $cacheDir;

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/analysis')]
        string $cacheDir
    ) {
        $this->cacheDir = $cacheDir;
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0775, true);
        }
    }

    // ── Dashboard depuis DB ───────────────────────────────────────────────────

    #[Route('/{id}', name: 'app_dashboard', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(ImportSession $session): Response
    {
        if ($session->getStatus() !== 'done') {
            $this->addFlash('warning', 'Cette session n\'a pas encore été analysée.');
            return $this->redirectToRoute('app_home');
        }

        $analysis = $session->getAnalysisResult() ?? [];
        $halls    = $analysis['halls'] ?? [];
        usort($halls, fn($a, $b) => ($a['hall'] ?? 1) <=> ($b['hall'] ?? 1));
        $analysis['halls'] = $halls;

        return $this->render('dashboard/show.html.twig', [
            'session'    => $session,
            'analysis'   => $analysis,
            'kpis'       => $analysis['kpis']    ?? [],
            'charts'     => $analysis['charts']  ?? [],
            'summary'    => $analysis['summary'] ?? '',
            'isLocal'    => false,
            'localToken' => null,
        ]);
    }

    // ── API : détail processus (hall + index) ─────────────────────────────────

    #[Route('/{id}/process/{hall}/{index}', name: 'app_dashboard_process', methods: ['GET'],
        requirements: ['id' => '\d+', 'hall' => '\d+', 'index' => '\d+'])]
    public function processDetail(ImportSession $session, int $hall, int $index): Response
    {
        $analysis = $session->getAnalysisResult() ?? [];
        $halls    = $analysis['halls'] ?? [];

        $found     = null;
        $foundHall = null;
        foreach ($halls as $h) {
            if (($h['hall'] ?? 1) !== $hall) continue;
            $foundHall = $h;
            foreach ($h['processes'] as $p) {
                if ((int)$p['index'] === $index) { $found = $p; break; }
            }
            if ($found) break;
        }

        if (!$found) {
            return $this->json(['error' => 'Process not found'], 404);
        }

        return $this->json([
            'process'   => $found,
            'sheetRows' => $this->buildSheetRows($found, $foundHall, $hall),
            'hallLabel' => 'Capacity _ Hall ' . $hall,
        ]);
    }

    // ── Dashboard local (sans MySQL) ──────────────────────────────────────────

    #[Route('/local/{token}', name: 'app_dashboard_local', methods: ['GET'],
        requirements: ['token' => '[a-f0-9]+'])]
    public function showLocal(string $token): Response
    {
        $jsonFile = $this->cacheDir . '/' . $token . '.json';
        if (!file_exists($jsonFile)) {
            $this->addFlash('error', 'Analyse introuvable.');
            return $this->redirectToRoute('app_import');
        }

        $data     = json_decode(file_get_contents($jsonFile), true);
        $analysis = $data['analysis'] ?? [];
        $halls    = $analysis['halls'] ?? [];
        usort($halls, fn($a, $b) => ($a['hall'] ?? 1) <=> ($b['hall'] ?? 1));
        $analysis['halls'] = $halls;

        return $this->render('dashboard/show_local.html.twig', [
            'fileName'   => $data['fileName'] ?? '',
            'createdAt'  => $data['createdAt'] ?? '',
            'analysis'   => $analysis,
            'kpis'       => $analysis['kpis']    ?? [],
            'charts'     => $analysis['charts']  ?? [],
            'summary'    => $analysis['summary'] ?? '',
            'isLocal'    => true,
            'localToken' => $token,
        ]);
    }

    // ── API local : détail processus ─────────────────────────────────────────

    #[Route('/local/{token}/process/{hall}/{index}', name: 'app_dashboard_process_local', methods: ['GET'],
        requirements: ['token' => '[a-f0-9]+', 'hall' => '\d+', 'index' => '\d+'])]
    public function processDetailLocal(string $token, int $hall, int $index): Response
    {
        $jsonFile = $this->cacheDir . '/' . $token . '.json';
        if (!file_exists($jsonFile)) {
            return $this->json(['error' => 'Not found'], 404);
        }

        $data  = json_decode(file_get_contents($jsonFile), true);
        $halls = $data['analysis']['halls'] ?? [];

        $found     = null;
        $foundHall = null;
        foreach ($halls as $h) {
            if (($h['hall'] ?? 1) !== $hall) continue;
            $foundHall = $h;
            foreach ($h['processes'] as $p) {
                if ((int)$p['index'] === $index) { $found = $p; break; }
            }
            if ($found) break;
        }

        if (!$found) {
            return $this->json(['error' => 'Process not found'], 404);
        }

        return $this->json([
            'process'   => $found,
            'sheetRows' => $this->buildSheetRows($found, $foundHall, $hall),
            'hallLabel' => 'Capacity _ Hall ' . $hall,
        ]);
    }

    // ── Construit lignes de comparaison pour le modal ─────────────────────────

    private function buildSheetRows(array $found, ?array $hallData, int $hall): array
    {
        if (!$hallData) return [$found];

        $allProcs = $hallData['processes'];

        if ($hall === 1) {
            // Hall 1 → tous les process principaux (bar chart comparatif)
            return array_values(array_filter($allProcs, fn($p) => (bool)$p['is_main']));
        }

        // Hall 2 → process principal + ses sous-lignes consécutives
        $rows    = [];
        $capture = false;
        foreach ($allProcs as $p) {
            if ((bool)$p['is_main'] && (int)$p['index'] === (int)$found['index']) {
                $capture = true;
                $rows[]  = $p;
                continue;
            }
            if ($capture) {
                if ((bool)$p['is_main']) break;
                $rows[] = $p;
            }
        }

        return $rows ?: [$found];
    }

    // ── Historique ────────────────────────────────────────────────────────────

    #[Route('', name: 'app_dashboard_list', methods: ['GET'])]
    public function list(ImportSessionRepository $repo): Response
    {
        $dbSessions    = [];
        $localSessions = [];

        try {
            $dbSessions = $repo->findRecentWithFiles(50);
        } catch (\Throwable) {}

        foreach (glob($this->cacheDir . '/*.json') as $f) {
            try {
                $d = json_decode(file_get_contents($f), true);
                if ($d && isset($d['token'])) $localSessions[] = $d;
            } catch (\Throwable) {}
        }

        usort($localSessions, fn($a, $b) => strcmp($b['createdAt'] ?? '', $a['createdAt'] ?? ''));

        return $this->render('dashboard/list.html.twig', [
            'sessions'      => $dbSessions,
            'localSessions' => $localSessions,
        ]);
    }

    // ── Suppression DB ────────────────────────────────────────────────────────

    #[Route('/{id}/delete', name: 'app_dashboard_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(
        ImportSession $session, Request $request, EntityManagerInterface $em
    ): Response {
        if (!$this->isCsrfTokenValid('delete_session_' . $session->getId(), $request->request->get('_token'))) {
            $this->addFlash('error', 'Token invalide.');
            return $this->redirectToRoute('app_dashboard_list');
        }
        $id = $session->getId();
        $em->remove($session);
        $em->flush();
        $this->addFlash('success', "Analyse #$id supprimée.");
        return $this->redirectToRoute('app_dashboard_list');
    }

    // ── Suppression JSON local ────────────────────────────────────────────────

    #[Route('/local/{token}/delete', name: 'app_dashboard_delete_local', methods: ['POST'],
        requirements: ['token' => '[a-f0-9]+'])]
    public function deleteLocal(string $token, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('delete_local_' . $token, $request->request->get('_token'))) {
            $this->addFlash('error', 'Token invalide.');
            return $this->redirectToRoute('app_dashboard_list');
        }
        $f = $this->cacheDir . '/' . $token . '.json';
        if (file_exists($f)) {
            unlink($f);
            $this->addFlash('success', 'Analyse locale supprimée.');
        }
        return $this->redirectToRoute('app_dashboard_list');
    }

    // ── Suppression totale ────────────────────────────────────────────────────

    #[Route('/delete-all', name: 'app_dashboard_delete_all', methods: ['POST'])]
    public function deleteAll(
        Request $request, ImportSessionRepository $repo, EntityManagerInterface $em
    ): Response {
        if (!$this->isCsrfTokenValid('delete_all_sessions', $request->request->get('_token'))) {
            $this->addFlash('error', 'Token invalide.');
            return $this->redirectToRoute('app_dashboard_list');
        }
        try {
            foreach ($repo->findAll() as $s) { $em->remove($s); }
            $em->flush();
        } catch (\Throwable) {}
        foreach (glob($this->cacheDir . '/*.json') as $f) { @unlink($f); }
        $this->addFlash('success', 'Toutes les analyses supprimées.');
        return $this->redirectToRoute('app_dashboard_list');
    }
}
