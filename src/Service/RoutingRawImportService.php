<?php

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Importe la feuille PPH du fichier ROUTING dans la table `routing`.
 *
 * Structure de la table (= structure exacte du fichier Excel) :
 *   id | material | op_ac | operation_text | nb_employees | pph
 *      | cycle_time | cycle_time_x_emp | short_text | work_ctr
 *
 * Colonnes Excel (feuille PPH) :
 *   B = Material
 *   C = OpAc
 *   D = Operation short text
 *   E = Number of employees
 *   F = PPH
 *   G = Cycle time (S)
 *   H = Cycle time (S) × Nb empl
 *   I = Short Text
 *   J = Work ctr
 */
class RoutingRawImportService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function import(string $filePath): array
    {
        $spreadsheet = IOFactory::load($filePath);

        // ── 1. Trouve la feuille PPH ──────────────────────────────────────────
        $sheet = null;
        foreach ($spreadsheet->getSheetNames() as $name) {
            if (strtolower(trim($name)) === 'pph') {
                $sheet = $spreadsheet->getSheetByName($name);
                break;
            }
        }
        if (!$sheet) {
            throw new \RuntimeException(
                'Feuille "PPH" introuvable. Feuilles disponibles : ' .
                implode(', ', $spreadsheet->getSheetNames())
            );
        }

        $rows = $sheet->toArray(null, true, true, true);

        // ── 2. Purge table routing ────────────────────────────────────────────
        $conn = $this->em->getConnection();
        $conn->executeStatement('DELETE FROM routing');
        $conn->executeStatement('ALTER TABLE routing AUTO_INCREMENT = 1');

        // ── 3. Import ligne par ligne ─────────────────────────────────────────
        $count   = 0;
        $skipped = 0;

        foreach ($rows as $rowNum => $row) {
            if ($rowNum <= 2) continue;

            $material = trim((string)($row['B'] ?? ''));
            if ($material === '') { $skipped++; continue; }

            $pph = $this->toFloat($row['F'] ?? null);
            if ($pph === null || $pph <= 0) { $skipped++; continue; }

            $opAc    = $conn->quote(trim((string)($row['C'] ?? '')));
            $opText  = $conn->quote(trim((string)($row['D'] ?? '')) ?: '');
            $nbEmp   = max(1, (int)($this->toFloat($row['E'] ?? 1) ?? 1));
            $ct      = round((float)($this->toFloat($row['G'] ?? 0) ?? 0), 4);
            $ctxEmp  = round((float)($this->toFloat($row['H'] ?? 0) ?? 0), 4);
            $sText   = $conn->quote(trim((string)($row['I'] ?? '')) ?: '');
            $wCtr    = $conn->quote(trim((string)($row['J'] ?? '')) ?: '');
            $matQ    = $conn->quote($material);

            $conn->executeStatement(
                "INSERT INTO routing
                   (material, op_ac, operation_text, nb_employees, pph,
                    cycle_time, cycle_time_x_emp, short_text, work_ctr)
                 VALUES ({$matQ}, {$opAc}, {$opText}, {$nbEmp}, {$pph},
                         {$ct}, {$ctxEmp}, {$sText}, {$wCtr})"
            );

            $count++;
        }

        $this->em->clear();

        // ── 4. Import table `structure` depuis la feuille "Structure" du même fichier ──
        try {
            $structSheet = null;
            foreach ($spreadsheet->getSheetNames() as $name) {
                $low = strtolower(trim($name));
                if (str_contains($low, 'struct')) {
                    $structSheet = $spreadsheet->getSheetByName($name);
                    break;
                }
            }

            if ($structSheet) {
                $structRows = $structSheet->toArray(null, true, true, true);

                // Trouve les colonnes Finished Good et SFG
                $headerRow = null; $fgCol = null; $sfgCol = null;
                foreach ($structRows as $rn => $row) {
                    $tmpFg = $tmpSfg = null;
                    foreach ($row as $col => $cell) {
                        $val = strtolower(trim((string)$cell));
                        if (!$tmpFg  && (str_contains($val, 'finished') || $val === 'fg' || $val === 'finished good')) {
                            $tmpFg = $col;
                        }
                        if (!$tmpSfg && (str_contains($val, 'sfg') || str_contains($val, 'semi'))) {
                            $tmpSfg = $col;
                        }
                    }
                    if ($tmpFg && $tmpSfg) {
                        $headerRow = $rn; $fgCol = $tmpFg; $sfgCol = $tmpSfg;
                        break;
                    }
                }

                // Fallback colonnes A et B
                if ($headerRow === null) { $headerRow = 1; $fgCol = 'A'; $sfgCol = 'B'; }

                // Purge et insert
                $conn->executeStatement('DELETE FROM structure');
                $conn->executeStatement('ALTER TABLE structure AUTO_INCREMENT = 1');
                $structCount = 0;
                foreach ($structRows as $rn => $row) {
                    if ($rn <= $headerRow) continue;
                    $fg  = trim((string)($row[$fgCol]  ?? ''));
                    $sfg = trim((string)($row[$sfgCol] ?? ''));
                    if ($fg === '' && $sfg === '') continue;
                    $conn->executeStatement(
                        "INSERT INTO structure (finished_good, sfg) VALUES ({$conn->quote($fg)}, {$conn->quote($sfg)})"
                    );
                    $structCount++;
                }
                $count_structure = $structCount;
            }
        } catch (\Throwable) {
            $count_structure = 0;
        }

        // ── 4. Synchronise routing_step.short_text depuis operation_text ──────
        // SEULEMENT pour les WorkCtr qui n'ont PAS de noms fixes manuels
        // Les noms SHB-* sont gérés manuellement et ne doivent pas être écrasés
        try {
            $conn->executeStatement("
                UPDATE routing_step rs
                JOIN (
                    SELECT work_ctr, operation_text
                    FROM (
                        SELECT work_ctr, operation_text, COUNT(*) as cnt,
                               ROW_NUMBER() OVER (PARTITION BY work_ctr ORDER BY COUNT(*) DESC) as rn
                        FROM routing
                        WHERE operation_text IS NOT NULL AND operation_text != ''
                        AND work_ctr IS NOT NULL AND work_ctr != ''
                        AND work_ctr NOT LIKE 'SHB-%'
                        GROUP BY work_ctr, operation_text
                    ) ranked
                    WHERE rn = 1
                ) top ON top.work_ctr = rs.work_ctr
                SET rs.short_text = top.operation_text
                WHERE rs.work_ctr IS NOT NULL AND rs.work_ctr != ''
                AND rs.work_ctr NOT LIKE 'SHB-%'
            ");
        } catch (\Throwable) {}

        return [
            'imported'          => $count,
            'skipped'           => $skipped,
            'structure_imported'=> $count_structure ?? 0,
        ];
    }

    private function toFloat(mixed $v): ?float
    {
        if ($v === null || $v === '') return null;
        $s = str_replace([' ', "\xc2\xa0"], '', (string)$v);
        $s = str_replace(',', '.', $s);
        $s = preg_replace('/[^\d.\-]/', '', $s);
        return is_numeric($s) ? (float)$s : null;
    }
}
