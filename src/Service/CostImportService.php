<?php

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Importe le fichier de coût usine (costing SAP) dans la table `cout`.
 *
 * Ne garde que 2 colonnes du fichier source : Material et Costing result.
 * La feuille et la position des colonnes sont détectées automatiquement en
 * cherchant la ligne d'en-tête contenant "Material" et "Costing result".
 *
 * La valeur "Costing result" est exprimée pour 1000 pièces (ex: 22.50 €
 * pour 1000 pièces → coût unitaire = 22.50 / 1000). Elle est stockée telle
 * quelle (brute) dans la table ; la division par 1000 se fait au calcul.
 */
class CostImportService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function import(string $filePath): array
    {
        $spreadsheet = IOFactory::load($filePath);

        // ── 1. Trouve la feuille + ligne d'en-tête avec "Material" et "Costing result" ──
        $sheet       = null;
        $headerRow   = null;
        $materialCol = null;
        $costCol     = null;

        foreach ($spreadsheet->getSheetNames() as $name) {
            $candidate = $spreadsheet->getSheetByName($name);
            $rows      = $candidate->toArray(null, true, true, false);

            foreach (array_slice($rows, 0, 10, true) as $rowNum => $row) {
                $tmpMat       = null;
                $tmpCost      = null;
                $tmpCostFuzzy = null;
                foreach ($row as $col => $cell) {
                    $val = strtolower(trim((string)$cell));
                    if ($val === 'material') $tmpMat = $col;
                    // Correspondance exacte prioritaire : évite de confondre avec
                    // "Costing Status" ou "Costing Variant", qui contiennent aussi "costing".
                    if ($val === 'costing result') $tmpCost = $col;
                    if ($tmpCostFuzzy === null && str_contains($val, 'costing') && !str_contains($val, 'status') && !str_contains($val, 'variant')) {
                        $tmpCostFuzzy = $col;
                    }
                }
                if ($tmpCost === null) $tmpCost = $tmpCostFuzzy;

                if ($tmpMat !== null && $tmpCost !== null) {
                    $sheet       = $candidate;
                    $headerRow   = $rowNum;
                    $materialCol = $tmpMat;
                    $costCol     = $tmpCost;
                    break 2;
                }
            }
        }

        if ($sheet === null || $headerRow === null) {
            throw new \RuntimeException(
                'Colonnes "Material" et "Costing result" introuvables dans le fichier de coût.'
            );
        }

        $rows = $sheet->toArray(null, true, true, false);

        // ── 2. Recrée la table `cout` ─────────────────────────────────────────
        $conn = $this->em->getConnection();
        $conn->executeStatement('DROP TABLE IF EXISTS cout');
        $conn->executeStatement("
            CREATE TABLE cout (
              id             INT AUTO_INCREMENT NOT NULL,
              material       VARCHAR(100) NOT NULL,
              costing_result DECIMAL(12,2) NOT NULL,
              PRIMARY KEY (id),
              INDEX idx_cout_material (material)
            ) DEFAULT CHARACTER SET utf8mb4
        ");

        // ── 3. Import ligne par ligne ─────────────────────────────────────────
        $count             = 0;
        $skippedNoMaterial = 0;
        $skippedNoCost     = 0;
        $samplesNoCost     = [];

        foreach ($rows as $rowNum => $row) {
            if ($rowNum <= $headerRow) continue;

            $material = trim((string)($row[$materialCol] ?? ''));
            if ($material === '') { $skippedNoMaterial++; continue; }

            $cost = $this->toFloat($row[$costCol] ?? null);
            if ($cost === null) {
                $skippedNoCost++;
                if (count($samplesNoCost) < 10) {
                    $samplesNoCost[] = [
                        'row'      => $rowNum,
                        'material' => $material,
                        'raw'      => (string)($row[$costCol] ?? ''),
                    ];
                }
                continue;
            }

            $conn->executeStatement(
                'INSERT INTO cout (material, costing_result) VALUES (?, ?)',
                [$material, $cost]
            );
            $count++;
        }

        $this->em->clear();

        return [
            'imported'            => $count,
            'skipped'             => $skippedNoMaterial + $skippedNoCost,
            'skipped_no_material' => $skippedNoMaterial,
            'skipped_no_cost'     => $skippedNoCost,
            'samples_no_cost'     => $samplesNoCost,
            'sheet_used'          => $sheet->getTitle(),
            'total_rows_in_sheet' => count($rows) - $headerRow,
        ];
    }

    private function toFloat(mixed $v): ?float
    {
        if ($v === null || $v === '') return null;

        if (is_int($v) || is_float($v)) return (float)$v;

        $s = str_replace([' ', "\xc2\xa0"], '', (string)$v);
        if (str_contains($s, ',') && str_contains($s, '.')) {
            $s = str_replace(',', '', $s);
        } else {
            $s = str_replace(',', '.', $s);
        }

        return is_numeric($s) ? (float)$s : null;
    }
}
