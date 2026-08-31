<?php

namespace App\Controller;

use App\Repository\EdiLineRepository;
use App\Repository\EdiRawRepository;
use App\Repository\RoutingStepRepository;
use App\Service\CapacityCalculatorService;
use App\Service\EdiImportService;
use App\Service\EdiRawImportService;
use App\Service\RoutingImportService;
use App\Service\RoutingRawImportService;
use App\Service\StructureImportService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/capacity')]
class CapacityController extends AbstractController
{
    #[Route('/import', name: 'capacity_import', methods: ['GET', 'POST'])]
    public function import(
        Request               $request,
        RoutingImportService  $routingImport,
        RoutingRawImportService $routingRawImport,
        EdiImportService      $ediImport,
        EdiRawImportService   $ediRawImport,
        StructureImportService $structureImport,
        RoutingStepRepository $routingRepo,
        EdiLineRepository     $ediRepo,
        EdiRawRepository      $ediRawRepo,
    ): Response {
        $stats = ['routing_count' => 0, 'edi_count' => 0, 'edi_raw_count' => 0, 'edi_materials' => 0];
        try {
            $stats['routing_count'] = $routingRepo->countAll();
            $stats['edi_count']     = $ediRepo->countAll();

            // Table edi (structure pivot) : compte les articles et les semaines
            $conn = $ediRawRepo->getEntityManager()->getConnection();
            $stats['edi_raw_count'] = (int)$conn->fetchOne('SELECT COUNT(*) FROM edi');
            $stats['edi_materials'] = $stats['edi_raw_count']; // 1 ligne = 1 article

            // Compte les colonnes semaines
            $weekCols = $conn->fetchAllAssociative(
                "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'edi'
                 AND COLUMN_NAME REGEXP '^w[0-9]{6}$'"
            );
            $stats['edi_weeks'] = count($weekCols);
            // Count structure rows
            try {
                $stats['structure_count'] = (int)$conn->fetchOne('SELECT COUNT(*) FROM structure');
            } catch (\Throwable) {
                $stats['structure_count'] = 0;
            }
        } catch (\Throwable) {}

        if ($request->isMethod('POST')) {
            $routingFile   = $request->files->get('routing_file');
            $ediFile       = $request->files->get('edi_file');
            $summaryFile   = $request->files->get('summary_file');
            $structureFile = $request->files->get('structure_file');

            $hasRouting   = $routingFile   !== null;
            $hasEdi       = $ediFile       !== null;
            $hasSummary   = $summaryFile   !== null;
            $hasStructure = $structureFile !== null;

            if (!$hasRouting && !$hasEdi && !$hasSummary && !$hasStructure) {
                $this->addFlash('error', 'Please select at least one file.');
                return $this->redirectToRoute('capacity_import');
            }

            if ($hasRouting) {
                try {
                    $summaryPath = $hasSummary ? $summaryFile->getPathname() : null;
                    $r = $routingImport->import($routingFile->getPathname(), $summaryPath);
                    $machMsg = $r['machines_found'] > 0
                        ? " {$r['machines_found']} processes with machines from Summary."
                        : " ⚠️ Please provide the Summary file for machine counts.";
                    $this->addFlash('success',
                        "✅ ROUTING imported: {$r['imported']} rows ({$r['skipped']} skipped)." . $machMsg
                    );
                } catch (\Throwable $e) {
                    $this->addFlash('error', '❌ ROUTING: ' . $e->getMessage());
                }

                try {
                    $rRaw = $routingRawImport->import($routingFile->getPathname());
                    $structMsg = $rRaw['structure_imported'] > 0
                        ? " Structure: {$rRaw['structure_imported']} rows loaded."
                        : '';
                    $this->addFlash('info',
                        "ℹ️ Routing table loaded: {$rRaw['imported']} rows." . $structMsg
                    );
                } catch (\Throwable $e) {
                    $this->addFlash('warning', '⚠️ Routing table: ' . $e->getMessage());
                }
            } elseif ($hasSummary) {
                try {
                    $r = $routingImport->updateMachinesOnly($summaryFile->getPathname());
                    $this->addFlash('success',
                        "✅ Machines updated: {$r['updated']} processes from Summary."
                    );
                } catch (\Throwable $e) {
                    $this->addFlash('error', '❌ Summary: ' . $e->getMessage());
                }
            }

            if ($hasEdi) {
                try {
                    $rRaw = $ediRawImport->import($ediFile->getPathname());
                    $this->addFlash('success',
                        "✅ EDI table loaded ({$rRaw['sheet_used']}): " .
                        "{$rRaw['rows_read']} lignes lues → {$rRaw['imported']} articles uniques."
                    );
                    if ($rRaw['duplicates_merged'] > 0 || $rRaw['skipped'] > 0) {
                        $this->addFlash('info',
                            "ℹ️ Détail : {$rRaw['duplicates_merged']} lignes fusionnées (Material en double), " .
                            "{$rRaw['skipped_empty']} lignes sans Material, " .
                            "{$rRaw['skipped_total_row']} lignes de total ignorées."
                        );
                    }
                } catch (\Throwable $e) {
                    $this->addFlash('error', '❌ EDI (edi table): ' . $e->getMessage());
                }

                try {
                    $r        = $ediImport->import($ediFile->getPathname());
                    $allWeeks = $r['weeks'] ?? [];
                    $wStr     = !empty($allWeeks)
                        ? implode(', ', array_slice($allWeeks, 0, 5)) . (count($allWeeks) > 5 ? '…' : '')
                        : '—';
                    $this->addFlash('info',
                        "ℹ️ EDI capacity: {$r['imported']} rows with demands. Weeks: $wStr"
                    );
                } catch (\Throwable $e) {
                    $this->addFlash('warning', '⚠️ EDI capacity: ' . $e->getMessage());
                }
            }

            // ── Import STRUCTURE (Finished Good + SFG) ───────────────────────
            if ($hasStructure) {
                try {
                    $r = $structureImport->import($structureFile->getPathname());
                    $this->addFlash('success',
                        "✅ Structure table loaded ({$r['sheet_used']}): " .
                        "{$r['imported']} rows (FG col: {$r['fg_col']}, SFG col: {$r['sfg_col']})."
                    );
                } catch (\Throwable $e) {
                    $this->addFlash('error', '❌ Structure: ' . $e->getMessage());
                }
            }

            return $this->redirectToRoute('capacity_dashboard');
        }

        return $this->render('capacity/import.html.twig', ['stats' => $stats]);
    }

    #[Route('', name: 'capacity_dashboard', methods: ['GET'])]
    public function dashboard(
        CapacityCalculatorService $calculator,
        RoutingStepRepository     $routingRepo,
        EdiLineRepository         $ediRepo,
        EdiRawRepository          $ediRawRepo,
    ): Response {
        $routingCount  = 0;
        $ediCount      = 0;
        $ediRawCount   = 0;
        try {
            $routingCount = $routingRepo->countAll();
            $ediCount     = $ediRepo->countAll();
            $ediRawCount  = $ediRawRepo->countAll();
        } catch (\Throwable) {}

        // Le dashboard nécessite le ROUTING + soit EDI soit table edi
        if ($routingCount === 0 || ($ediCount === 0 && $ediRawCount === 0)) {
            return $this->render('capacity/empty.html.twig', [
                'routingCount' => $routingCount,
                'ediCount'     => max($ediCount, $ediRawCount),
            ]);
        }

        $result = $calculator->calculer();

        return $this->render('capacity/dashboard.html.twig', [
            'results'        => $result['data'],
            'weeks'          => $result['weeks'],
            'noMatch'        => $result['no_match'],
            'noMatchDetails' => $result['no_match_details'] ?? [],
            'plantTotals'    => $result['plant_totals'] ?? [],
            'capaciteHebdo'  => CapacityCalculatorService::CAPACITE_PAR_MACHINE,
            'routingCount'   => $routingCount,
            'ediCount'       => $ediRawCount > 0 ? $ediRawCount : $ediCount,
        ]);
    }

    // ── Vider table EDI ───────────────────────────────────────────────────────

    #[Route('/clear-edi', name: 'capacity_clear_edi', methods: ['POST'])]
    public function clearEdi(
        Request                $request,
        EntityManagerInterface $em,
    ): Response {
        if (!$this->isCsrfTokenValid('clear_edi', $request->request->get('_token'))) {
            $this->addFlash('error', 'Invalid token.');
            return $this->redirectToRoute('capacity_import');
        }

        try {
            $conn    = $em->getConnection();
            $deleted = $conn->executeStatement('DELETE FROM edi');
            $conn->executeStatement('ALTER TABLE edi AUTO_INCREMENT = 1');
            $this->addFlash('success', "✅ EDI table cleared — $deleted rows deleted.");
        } catch (\Throwable $e) {
            $this->addFlash('error', '❌ Error: ' . $e->getMessage());
        }

        return $this->redirectToRoute('capacity_import');
    }

    // ── AJAX : modifier nb_machines d'un WorkCtr ─────────────────────────────

    #[Route('/update-machines', name: 'capacity_update_machines', methods: ['POST'])]
    public function updateMachines(
        Request               $request,
        RoutingStepRepository $routingRepo,
        EntityManagerInterface $em,
    ): JsonResponse {
        try {
            $data     = json_decode($request->getContent(), true);
            $workCtr  = trim((string)($data['work_ctr']  ?? ''));
            $nb       = (int)($data['nb_machines'] ?? 0);

            if ($workCtr === '' || $nb < 1) {
                return $this->json(['success' => false, 'message' => 'Invalid parameters.']);
            }

            // Met à jour tous les RoutingStep avec ce WorkCtr
            $em->createQueryBuilder()
                ->update('App\Entity\RoutingStep', 'r')
                ->set('r.nbMachines', ':nb')
                ->where('r.workCtr = :wc')
                ->setParameter('nb', $nb)
                ->setParameter('wc', $workCtr)
                ->getQuery()
                ->execute();

            $em->flush();

            return $this->json([
                'success'     => true,
                'work_ctr'    => $workCtr,
                'nb_machines' => $nb,
                'capacite'    => round(112.5 * $nb, 1),
            ]);
        } catch (\Throwable $e) {
            return $this->json(['success' => false, 'message' => $e->getMessage()]);
        }
    }
}
