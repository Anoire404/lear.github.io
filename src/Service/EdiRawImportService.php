<?php

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Importe le fichier EDI dans la table `edi`.
 *
 * Structure pivot : une ligne par article, une colonne par semaine.
 *   id | material | project_name | w202630 | w202631 | ... | w202642
 *
 * La table est recrée à chaque import selon les semaines du fichier.
 */
class EdiRawImportService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function import(string $filePath): array
    {
        $spreadsheet = IOFactory::load($filePath);

        // ── 1. Trouve la feuille EDI ──────────────────────────────────────────
        $sheet = null;
        foreach ($spreadsheet->getSheetNames() as $name) {
            $clean = strtolower(trim($name));
            if (str_starts_with($clean, 'edi') || $name === 'Feuil3') {
                $sheet = $spreadsheet->getSheetByName($name);
                break;
            }
        }
        // Fallback : cherche la feuille qui contient "material"
        if (!$sheet) {
            foreach ($spreadsheet->getSheetNames() as $name) {
                $candidate = $spreadsheet->getSheetByName($name);
                $arr = $candidate->toArray(null, true, true, true);
                foreach (array_slice($arr, 0, 5, true) as $row) {
                    foreach ($row as $cell) {
                        if (str_contains(strtolower(trim((string)$cell)), 'material')) {
                            $sheet = $candidate;
                            break 3;
                        }
                    }
                }
            }
        }
        if (!$sheet) $sheet = $spreadsheet->getSheet(0);

        $rows = $sheet->toArray(null, true, true, true);

        // ── 2. Trouve la ligne d'en-tête ─────────────────────────────────────
        $headerRow   = null;
        $materialCol = null;
        $projectCol  = null;
        $weekCols    = [];

        foreach ($rows as $rowNum => $row) {
            $tmpMat   = null;
            $tmpProj  = null;
            $tmpWeeks = [];
            $hasMat   = false;

            foreach ($row as $col => $cell) {
                $val = trim((string)$cell);
                $low = strtolower($val);
                if (!$hasMat && str_contains($low, 'material')) {
                    $hasMat = true;
                    $tmpMat = $col;
                }
                if ($tmpProj === null && str_contains($low, 'project')) {
                    $tmpProj = $col;
                }
                if (preg_match('/^(20\d{4})$/', $val, $m)) {
                    $tmpWeeks[$col] = (int)$m[1];
                }
            }

            if ($hasMat && !empty($tmpWeeks)) {
                $headerRow   = $rowNum;
                $materialCol = $tmpMat;
                $projectCol  = $tmpProj;
                $weekCols    = $tmpWeeks;
                break;
            }
        }

        if ($headerRow === null || empty($weekCols)) {
            throw new \RuntimeException(
                'En-tête EDI introuvable (colonnes Material + semaines YYYYWW). ' .
                'Feuille : "' . $sheet->getTitle() . '"'
            );
        }

        // ── 3. Filtre les doublons de colonnes semaines ───────────────────────
        $filteredWeeks = $this->filterWeekColumns($rows, $weekCols, $headerRow);

        // ── 4. Recrée la table `edi` ──────────────────────────────────────────
        $conn    = $this->em->getConnection();
        $weeks   = array_values($filteredWeeks);

        $conn->executeStatement('DROP TABLE IF EXISTS edi');

        $weekColsDefs = array_map(fn($w) => "`w{$w}` INT NOT NULL DEFAULT 0", $weeks);
        $weekColsSQL  = !empty($weekColsDefs)
            ? ",\n  " . implode(",\n  ", $weekColsDefs)
            : '';

        $conn->executeStatement("
            CREATE TABLE edi (
              id           INT AUTO_INCREMENT NOT NULL,
              material     VARCHAR(100) NOT NULL,
              project_name VARCHAR(255) NULL{$weekColsSQL},
              PRIMARY KEY (id),
              UNIQUE KEY uq_edi_material (material),
              INDEX idx_edi_material (material)
            ) DEFAULT CHARACTER SET utf8mb4
        ");

        // ── 5. Agrège les données ─────────────────────────────────────────────
        // Un même Material peut apparaître sur plusieurs lignes (projets/clients
        // différents) : on garde le premier project_name non vide rencontré.
        $data             = [];
        $projectName      = [];
        $skippedEmpty     = 0;
        $skippedTotalRow  = 0;
        $duplicatesMerged = 0;
        $rowsRead         = 0;

        foreach ($rows as $rowNum => $row) {
            if ($rowNum <= $headerRow) continue;
            $rowsRead++;

            $material = trim((string)($row[$materialCol] ?? ''));
            if ($material === '') { $skippedEmpty++; continue; }

            // Ignore les erreurs d'Excel (#DIV/0!, #N/A) et les lignes de total/somme
            $lowMat = strtolower($material);
            if (str_starts_with($material, '#') || str_contains($lowMat, 'total') || str_contains($lowMat, 'somme') || str_contains($lowMat, 'grand')) {
                $skippedTotalRow++;
                continue;
            }

            if (isset($data[$material])) $duplicatesMerged++;

            if ($projectCol !== null && !isset($projectName[$material])) {
                $proj = trim((string)($row[$projectCol] ?? ''));
                if ($proj !== '') $projectName[$material] = $proj;
            }

            foreach ($filteredWeeks as $col => $week) {
                $qty = $this->toInt($row[$col] ?? null);
                $data[$material][$week] = ($data[$material][$week] ?? 0) + $qty;
            }
        }

        $skipped = $skippedEmpty + $skippedTotalRow;

        // ── 6. Insert en masse ────────────────────────────────────────────────
        $cols = implode(', ', array_map(fn($w) => "`w{$w}`", $weeks));

        $count = 0;
        foreach ($data as $material => $weekQty) {
            // Utilise quote() pour éviter les problèmes avec les ? dans DBAL
            $materialEsc = $conn->quote($material);
            $projectEsc  = $conn->quote($projectName[$material] ?? '');
            $vals        = implode(', ', array_map(
                fn($w) => (int)($weekQty[$w] ?? 0),
                $weeks
            ));
            $valsPart = $vals !== '' ? ", {$vals}" : '';

            $conn->executeStatement(
                "INSERT INTO edi (material, project_name, {$cols}) VALUES ({$materialEsc}, {$projectEsc}{$valsPart})"
            );
            $count++;
        }

        $this->em->clear();

        return [
            'imported'          => $count,
            'skipped'           => $skipped,
            'skipped_empty'     => $skippedEmpty,
            'skipped_total_row' => $skippedTotalRow,
            'duplicates_merged' => $duplicatesMerged,
            'rows_read'         => $rowsRead,
            'weeks'             => $weeks,
            'nb_weeks'          => count($weeks),
            'nb_articles'       => $count,
            'sheet_used'        => $sheet->getTitle(),
        ];
    }

    /**
     * Filtre les colonnes doublons (même numéro semaine ou colonnes formule identiques).
     */
    private function filterWeekColumns(array $rows, array $weekCols, int $headerRow): array
    {
        $seenWeeks = [];
        $seenHash  = [];
        $result    = [];

        foreach ($weekCols as $col => $week) {
            if (isset($seenWeeks[$week])) continue;

            $vals = [];
            foreach ($rows as $rn => $row) {
                if ($rn <= $headerRow) continue;
                $vals[] = $this->toInt($row[$col] ?? null);
            }

            $hash = md5(implode(',', $vals));
            if (isset($seenHash[$hash])) continue;

            $seenWeeks[$week] = true;
            $seenHash[$hash]  = true;
            $result[$col]     = $week;
        }

        return $result;
    }

    private function toInt(mixed $v): int
    {
        if ($v === null || $v === '') return 0;
        $s = str_replace([' ', "\xc2\xa0", ','], '', (string)$v);
        // "1.500" → 1500 (séparateur milliers)
        if (preg_match('/^\d+\.\d{3}$/', $s)) $s = str_replace('.', '', $s);
        // Valeur décimale → 0
        if (str_contains($s, '.')) return 0;
        $c = preg_replace('/[^\d]/', '', $s);
        return is_numeric($c) ? (int)$c : 0;
    }
}
