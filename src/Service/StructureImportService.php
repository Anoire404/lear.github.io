<?php

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Importe la table `structure` depuis le fichier ROUTING.
 *
 * Colonnes chargées :
 *   - finished_good : code du produit fini (Finished Good)
 *   - sfg           : code du semi-fini (SFG / Semi-Finished Good)
 *
 * Le service cherche automatiquement les colonnes nommées
 * "finished good", "fg", "sfg", "semi-finished", etc.
 */
class StructureImportService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function import(string $filePath): array
    {
        $spreadsheet = IOFactory::load($filePath);

        // ── 1. Trouve la feuille Structure ───────────────────────────────────
        $sheet = null;
        foreach ($spreadsheet->getSheetNames() as $name) {
            $low = strtolower(trim($name));
            if (str_contains($low, 'struct') || str_contains($low, 'bom') || str_contains($low, 'structure')) {
                $sheet = $spreadsheet->getSheetByName($name);
                break;
            }
        }
        // Fallback : cherche la feuille avec "finished good" dans ses colonnes
        if (!$sheet) {
            foreach ($spreadsheet->getSheetNames() as $name) {
                $candidate = $spreadsheet->getSheetByName($name);
                $arr = $candidate->toArray(null, true, true, true);
                foreach (array_slice($arr, 0, 5, true) as $row) {
                    foreach ($row as $cell) {
                        $low = strtolower(trim((string)$cell));
                        if (str_contains($low, 'finished') || str_contains($low, 'sfg')) {
                            $sheet = $candidate;
                            break 3;
                        }
                    }
                }
            }
        }
        if (!$sheet) {
            // Dernière tentative : prend la dernière feuille
            $names = $spreadsheet->getSheetNames();
            $sheet = $spreadsheet->getSheetByName(end($names));
        }

        $rows = $sheet->toArray(null, true, true, true);

        // ── 2. Trouve les colonnes Finished Good et SFG ───────────────────────
        $headerRow = null;
        $fgCol     = null;
        $sfgCol    = null;

        foreach ($rows as $rowNum => $row) {
            $tmpFg = $tmpSfg = null;
            foreach ($row as $col => $cell) {
                $val = strtolower(trim((string)$cell));
                if (!$tmpFg && (str_contains($val, 'finished') || $val === 'fg')) {
                    $tmpFg = $col;
                }
                if (!$tmpSfg && (str_contains($val, 'sfg') || str_contains($val, 'semi'))) {
                    $tmpSfg = $col;
                }
            }
            if ($tmpFg && $tmpSfg) {
                $headerRow = $rowNum;
                $fgCol     = $tmpFg;
                $sfgCol    = $tmpSfg;
                break;
            }
        }

        if ($headerRow === null) {
            // Si pas de header trouvé, essaie colonnes A et B
            $headerRow = 1;
            $fgCol     = 'A';
            $sfgCol    = 'B';
        }

        // ── 3. Purge et import ────────────────────────────────────────────────
        $conn = $this->em->getConnection();
        $conn->executeStatement('DELETE FROM structure');
        $conn->executeStatement('ALTER TABLE structure AUTO_INCREMENT = 1');

        $count   = 0;
        $skipped = 0;

        foreach ($rows as $rowNum => $row) {
            if ($rowNum <= $headerRow) continue;

            $fg  = trim((string)($row[$fgCol]  ?? ''));
            $sfg = trim((string)($row[$sfgCol] ?? ''));

            if ($fg === '' && $sfg === '') { $skipped++; continue; }

            $fgEsc  = $conn->quote($fg  ?: '');
            $sfgEsc = $conn->quote($sfg ?: '');

            $conn->executeStatement(
                "INSERT INTO structure (finished_good, sfg) VALUES ($fgEsc, $sfgEsc)"
            );
            $count++;
        }

        $this->em->clear();

        return [
            'imported'   => $count,
            'skipped'    => $skipped,
            'fg_col'     => $fgCol,
            'sfg_col'    => $sfgCol,
            'sheet_used' => $sheet->getTitle(),
        ];
    }
}
