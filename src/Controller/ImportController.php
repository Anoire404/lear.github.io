<?php

namespace App\Controller;

use App\Entity\ExcelFile;
use App\Entity\ImportSession;
use App\Service\ExcelService;
use App\Service\ProductionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/import')]
class ImportController extends AbstractController
{
    private string $cacheDir;

    public function __construct(
        private readonly ExcelService           $excelService,
        private readonly ProductionService      $productionService,
        private readonly EntityManagerInterface $em,
        #[Autowire('%kernel.project_dir%/var/analysis')]
        string $cacheDir
    ) {
        $this->cacheDir = $cacheDir;
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0775, true);
        }
    }

    // ── Formulaire ────────────────────────────────────────────────────────────

    #[Route('', name: 'app_import', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('import/index.html.twig');
    }

    // ── Upload ────────────────────────────────────────────────────────────────

    #[Route('/upload', name: 'app_import_upload', methods: ['POST'])]
    public function upload(Request $request): Response
    {
        $file = $request->files->get('excel1');

        if (!$file) {
            $this->addFlash('error', 'Veuillez sélectionner un fichier Excel.');
            return $this->redirectToRoute('app_import');
        }

        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['xlsx', 'xls', 'csv'])) {
            $this->addFlash('error', "Format .$ext non supporté.");
            return $this->redirectToRoute('app_import');
        }

        if ($file->getSize() > 30 * 1024 * 1024) {
            $this->addFlash('error', 'Fichier > 30 Mo.');
            return $this->redirectToRoute('app_import');
        }

        try {
            $fileData = $this->excelService->handleUpload($file, 1);

            if ($fileData['isSummary'] ?? false) {
                return $this->runAnalysis($fileData, []);
            }

            $map = $this->productionService->detectColumns($fileData['columns'] ?? []);

            if (!$map['cycletime']) {
                $request->getSession()->set('pending_file_data', $fileData);
                return $this->render('import/mapping.html.twig', [
                    'columns'  => $fileData['columns'],
                    'fileName' => $fileData['fileName'],
                    'map'      => $map,
                ]);
            }

            return $this->runAnalysis($fileData, $map);

        } catch (\Throwable $e) {
            $this->addFlash('error', 'Erreur lecture fichier : ' . $e->getMessage());
            return $this->redirectToRoute('app_import');
        }
    }

    // ── Mapping manuel ────────────────────────────────────────────────────────

    #[Route('/mapping', name: 'app_import_mapping', methods: ['POST'])]
    public function mapping(Request $request): Response
    {
        $fileData = $request->getSession()->get('pending_file_data');
        if (!$fileData) {
            $this->addFlash('error', 'Session expirée. Réimportez le fichier.');
            return $this->redirectToRoute('app_import');
        }

        $map = [
            'process'    => $request->request->get('col_process')    ?: null,
            'costcenter' => $request->request->get('col_costcenter') ?: null,
            'machines'   => $request->request->get('col_machines')   ?: null,
            'qty'        => $request->request->get('col_qty')        ?: null,
            'cycletime'  => $request->request->get('col_cycletime')  ?: null,
        ];

        if (!$map['cycletime']) {
            $this->addFlash('error', 'La colonne A_Cycle Time est obligatoire.');
            return $this->render('import/mapping.html.twig', [
                'columns'  => $fileData['columns'],
                'fileName' => $fileData['fileName'],
                'map'      => $map,
            ]);
        }

        $request->getSession()->remove('pending_file_data');
        return $this->runAnalysis($fileData, $map);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Analyse + sauvegarde DB + sauvegarde JSON locale
    // ─────────────────────────────────────────────────────────────────────────

    private function runAnalysis(array $fileData, array $map): Response
    {
        // 1. Calcul de l'analyse (pas besoin de DB pour ça)
        try {
            $analysis = $this->productionService->analyze($fileData, $map);
        } catch (\Throwable $e) {
            $this->addFlash('error', 'Erreur analyse : ' . $e->getMessage());
            return $this->redirectToRoute('app_import');
        }

        // 2. Sauvegarde JSON locale (fonctionne sans MySQL)
        $token     = bin2hex(random_bytes(12));
        $jsonFile  = $this->cacheDir . '/' . $token . '.json';
        $jsonData  = [
            'token'       => $token,
            'fileName'    => $fileData['fileName'],
            'createdAt'   => date('Y-m-d H:i:s'),
            'analysis'    => $analysis,
        ];
        file_put_contents($jsonFile, json_encode($jsonData, JSON_UNESCAPED_UNICODE));

        // 3. Sauvegarde en base de données (optionnel — peut échouer)
        $sessionId = null;
        try {
            $session = new ImportSession();
            $session->setStatus('processing');
            $this->em->persist($session);
            $this->em->flush();

            $excelFile = new ExcelFile();
            $excelFile->setOriginalName($fileData['fileName'])
                      ->setStoredName($fileData['storedName'])
                      ->setFileSize($fileData['fileSize'])
                      ->setFileIndex(1)
                      ->setRowCount($fileData['rowCount'])
                      ->setColumnCount(count($fileData['columns']))
                      ->setColumns($fileData['columns'])
                      ->setStats($fileData['stats'] ?? [])
                      ->setSession($session);

            $this->em->persist($excelFile);
            $session->addExcelFile($excelFile);

            $session->setStatus('done')
                    ->setSummary($analysis['summary'] ?? '')
                    ->setAnalysisResult($analysis)
                    ->setAnalyzedAt(new \DateTimeImmutable());

            $this->em->flush();
            $sessionId = $session->getId();

        } catch (\Throwable $e) {
            // DB indisponible → on continue avec le fichier JSON local
        }

        $nb = count($analysis['processes']);
        $this->addFlash('success', "$nb processus analysés — A_PPH calculé avec succès.");

        // Redirige vers DB si disponible, sinon vers la vue locale
        if ($sessionId) {
            return $this->redirectToRoute('app_dashboard', ['id' => $sessionId]);
        }

        return $this->redirectToRoute('app_dashboard_local', ['token' => $token]);
    }
}
