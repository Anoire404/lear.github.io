<?php

namespace App\Controller;

use App\Service\CostImportService;
use App\Service\PricePerPieceImportService;
use App\Service\RevenueCalculatorService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/revenue')]
class RevenueController extends AbstractController
{
    #[Route('/import', name: 'revenue_import', methods: ['GET', 'POST'])]
    public function import(
        Request                    $request,
        PricePerPieceImportService $priceImport,
        CostImportService          $costImport,
        EntityManagerInterface     $em,
    ): Response {
        $count     = 0;
        $costCount = 0;
        try {
            $count = (int)$em->getConnection()->fetchOne('SELECT COUNT(*) FROM prix_par_piece');
        } catch (\Throwable) {}
        try {
            $costCount = (int)$em->getConnection()->fetchOne('SELECT COUNT(*) FROM cout');
        } catch (\Throwable) {}

        if ($request->isMethod('POST')) {
            $priceFile = $request->files->get('price_file');
            $costFile  = $request->files->get('cost_file');

            if ($priceFile === null && $costFile === null) {
                $this->addFlash('error', 'Veuillez sélectionner un fichier.');
                return $this->redirectToRoute('revenue_import');
            }

            if ($priceFile !== null) {
                try {
                    $r = $priceImport->import($priceFile->getPathname());
                    $this->addFlash('success',
                        "✅ Prix importés ({$r['sheet_used']}) : {$r['imported']} articles sur {$r['total_rows_in_sheet']} lignes de données."
                    );
                    if ($r['skipped'] > 0) {
                        $this->addFlash('warning',
                            "⚠️ {$r['skipped']} lignes ignorées : " .
                            "{$r['skipped_no_material']} sans Material, " .
                            "{$r['skipped_no_amount']} sans Amount valide."
                        );
                    }
                    if (!empty($r['samples_no_amount'])) {
                        $samples = array_map(
                            fn($s) => "ligne {$s['row']} ({$s['material']}) = \"{$s['raw']}\"",
                            $r['samples_no_amount']
                        );
                        $this->addFlash('info', "ℹ️ Exemples Amount invalide : " . implode(' · ', $samples));
                    }
                } catch (\Throwable $e) {
                    $this->addFlash('error', '❌ Prix : ' . $e->getMessage());
                }
            }

            if ($costFile !== null) {
                try {
                    $r = $costImport->import($costFile->getPathname());
                    $this->addFlash('success',
                        "✅ Coûts importés ({$r['sheet_used']}) : {$r['imported']} articles sur {$r['total_rows_in_sheet']} lignes de données."
                    );
                    if ($r['skipped'] > 0) {
                        $this->addFlash('warning',
                            "⚠️ {$r['skipped']} lignes ignorées : " .
                            "{$r['skipped_no_material']} sans Material, " .
                            "{$r['skipped_no_cost']} sans Costing result valide."
                        );
                    }
                    if (!empty($r['samples_no_cost'])) {
                        $samples = array_map(
                            fn($s) => "ligne {$s['row']} ({$s['material']}) = \"{$s['raw']}\"",
                            $r['samples_no_cost']
                        );
                        $this->addFlash('info', "ℹ️ Exemples Costing result invalide : " . implode(' · ', $samples));
                    }
                } catch (\Throwable $e) {
                    $this->addFlash('error', '❌ Coût : ' . $e->getMessage());
                }
            }

            return $this->redirectToRoute('revenue_dashboard');
        }

        return $this->render('revenue/import.html.twig', ['count' => $count, 'costCount' => $costCount]);
    }

    #[Route('', name: 'revenue_dashboard', methods: ['GET'])]
    public function dashboard(
        EntityManagerInterface   $em,
        RevenueCalculatorService $calculator,
    ): Response {
        $priceCount = 0;
        $ediCount   = 0;
        try {
            $conn       = $em->getConnection();
            $priceCount = (int)$conn->fetchOne('SELECT COUNT(*) FROM prix_par_piece');
            $ediCount   = (int)$conn->fetchOne('SELECT COUNT(*) FROM edi');
        } catch (\Throwable) {}

        if ($priceCount === 0 || $ediCount === 0) {
            return $this->render('revenue/empty.html.twig', [
                'priceCount' => $priceCount,
                'ediCount'   => $ediCount,
            ]);
        }

        $result = $calculator->calculer();

        return $this->render('revenue/dashboard.html.twig', $result);
    }
}
