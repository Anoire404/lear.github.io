<?php

namespace App\Service;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * ExcelService – Lecture robuste des fichiers Excel LEAR
 *
 * Lit la feuille Summary_ Hall 1 (ou 2) directement si elle existe,
 * sinon lit la première feuille de données disponible.
 */
class ExcelService
{
    private string $uploadDir;

    public function __construct(
        #[Autowire('%kernel.project_dir%/public/uploads')]
        string $uploadDir
    ) {
        $this->uploadDir = $uploadDir;
        if (!is_dir($this->uploadDir)) {
            mkdir($this->uploadDir, 0775, true);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Upload
    // ─────────────────────────────────────────────────────────────────────────

    public function handleUpload(UploadedFile $file, int $index): array
    {
        $storedName = sprintf('%s_%d_%s.%s',
            date('Ymd_His'), $index, uniqid(),
            $file->getClientOriginalExtension()
        );
        $file->move($this->uploadDir, $storedName);
        $fullPath = $this->uploadDir . DIRECTORY_SEPARATOR . $storedName;

        $parsed               = $this->parseFile($fullPath, $file->getClientOriginalName());
        $parsed['storedName'] = $storedName;
        $parsed['fileSize']   = filesize($fullPath);
        return $parsed;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Parse principal
    // ─────────────────────────────────────────────────────────────────────────

    public function parseFile(string $path, string $originalName): array
    {
        $spreadsheet = IOFactory::load($path);
        $sheetNames  = $spreadsheet->getSheetNames();

        // ── 1. Cherche une feuille Summary ──────────────────────────────────
        $summarySheets = [];
        foreach ($sheetNames as $name) {
            if (stripos($name, 'summary') !== false) {
                $summarySheets[] = $name;
            }
        }
        // Hall 1 always first
        usort($summarySheets, function($a, $b) {
            $ha = str_contains(strtolower($a), 'hall 2') ? 2 : 1;
            $hb = str_contains(strtolower($b), 'hall 2') ? 2 : 1;
            return $ha - $hb;
        });

        // ── 2. Parse chaque feuille Summary ─────────────────────────────────
        $sheetsData = [];

        if (!empty($summarySheets)) {
            foreach ($summarySheets as $sn) {
                $sheet = $spreadsheet->getSheetByName($sn);
                $rows  = $this->parseSummarySheet($sheet);
                if (!empty($rows)) {
                    $sheetsData[$sn] = $rows;
                }
            }
        }

        // ── 3. Fallback : toutes les feuilles non-summary ────────────────────
        if (empty($sheetsData)) {
            foreach ($sheetNames as $sn) {
                $sheet = $spreadsheet->getSheetByName($sn);
                $rows  = $this->parseGenericSheet($sheet);
                if (!empty($rows)) {
                    $sheetsData[$sn] = $rows;
                }
            }
        }

        // Colonnes du premier onglet non vide
        $firstNonEmpty = null;
        foreach ($sheetsData as $name => $rows) {
            if (!empty($rows)) { $firstNonEmpty = $name; break; }
        }
        $firstSheet = $firstNonEmpty ? $sheetsData[$firstNonEmpty] : [];
        $columns    = !empty($firstSheet) ? array_keys($firstSheet[0]) : [];

        return [
            'fileName'   => $originalName,
            'sheetNames' => array_keys($sheetsData),
            'sheets'     => $sheetsData,
            'columns'    => $columns,
            'rowCount'   => count($firstSheet),
            'stats'      => [],
            'isSummary'  => !empty($summarySheets),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Parse feuille Summary LEAR
    //  Structure : headers sur une ligne quelconque, données en dessous
    //  Colonnes clés : Process, Cost center, N of machines, Qty of parts,
    //                  A_Cycle time, A_PPH
    // ─────────────────────────────────────────────────────────────────────────

    private function parseSummarySheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): array
    {
        $highestRow = $sheet->getHighestRow();
        $highestCol = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        // Lit toutes les cellules en brut
        $raw = [];
        for ($r = 1; $r <= $highestRow; $r++) {
            $row = [];
            for ($c = 1; $c <= $highestCol; $c++) {
                $coord = Coordinate::stringFromColumnIndex($c) . $r;
                $row[] = $sheet->cellExists($coord)
                    ? $this->getCellValue($sheet->getCell($coord))
                    : null;
            }
            $raw[] = $row;
        }

        // Trouve la ligne d'en-têtes (contient "Process" ET "Cost center")
        $headerIdx = null;
        foreach ($raw as $i => $row) {
            $rowText = implode('|', array_map(fn($v) => strtolower(trim((string)$v)), $row));
            // Doit contenir EXACTEMENT "process" et "cost" et "cycle"
            if (str_contains($rowText, 'process') && str_contains($rowText, 'cost') && str_contains($rowText, 'cycle')) {
                $headerIdx = $i;
                break;
            }
        }

        if ($headerIdx === null) return [];

        $headers = $raw[$headerIdx];

        // Identifie les colonnes par leur en-tête
        $colMap = [];
        foreach ($headers as $ci => $h) {
            $hl = strtolower(trim((string)$h));
            if (str_contains($hl, 'process'))                                                       $colMap['process']    = $ci;
            elseif (str_contains($hl, 'cost'))                                                    $colMap['costcenter'] = $ci;
            elseif (str_contains($hl, 'n of machine') || str_contains($hl, 'n of machines'))     $colMap['machines']   = $ci;
            elseif ($hl === 'qty of parts' || str_contains($hl, 'qty of part'))                  $colMap['qty']        = $ci;
            elseif (str_contains($hl, 'a_cycle') || $hl === 'a_cycle time' || $hl === 'cycle time') $colMap['cycletime'] = $ci;
            elseif ($hl === 'a_pph' || $hl === 'a_pph ')                                         $colMap['a_pph']      = $ci;
        }

        // Colonnes minimales requises
        if (!isset($colMap['process'], $colMap['cycletime'])) return [];

        // Lit les données (jusqu'à la première ligne vide après l'en-tête)
        $rows = [];
        for ($i = $headerIdx + 1; $i < count($raw); $i++) {
            $row = $raw[$i];

            $process = trim((string)($row[$colMap['process']] ?? ''));
            if ($process === '') continue; // ligne vide ou sans process → stop

            // Vérifie que c'est une ligne de process (pas un total ou sous-ligne)
            $ct = $this->toFloat($row[$colMap['cycletime']] ?? null);
            if ($ct === null || $ct <= 0) continue;

            $rows[] = [
                'Process'      => $process,
                'Cost center'  => trim((string)($row[$colMap['costcenter']] ?? '')),
                'N of machines'=> isset($colMap['machines']) ? $this->toFloat($row[$colMap['machines']] ?? null) : null,
                'Qty of parts' => isset($colMap['qty'])      ? $this->toFloat($row[$colMap['qty']]      ?? null) : null,
                'A_Cycle time' => $ct,
                'A_PPH'        => isset($colMap['a_pph'])    ? $this->toFloat($row[$colMap['a_pph']]    ?? null) : null,
            ];
        }

        return $rows;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Parse générique (fallback)
    // ─────────────────────────────────────────────────────────────────────────

    private function parseGenericSheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): array
    {
        $highestRow = $sheet->getHighestRow();
        $highestCol = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        $raw = [];
        for ($r = 1; $r <= $highestRow; $r++) {
            $row = [];
            for ($c = 1; $c <= $highestCol; $c++) {
                $coord = Coordinate::stringFromColumnIndex($c) . $r;
                $row[] = $sheet->cellExists($coord)
                    ? $this->getCellValue($sheet->getCell($coord))
                    : null;
            }
            $raw[] = $row;
        }

        // Cherche la ligne d'en-têtes (≥3 cellules non vides)
        $headerIdx = null;
        foreach ($raw as $i => $row) {
            $nonEmpty = array_filter($row, fn($v) => $v !== null && $v !== '');
            if (count($nonEmpty) >= 3) { $headerIdx = $i; break; }
        }
        if ($headerIdx === null) return [];

        $headers  = $raw[$headerIdx];
        $jsonRows = [];

        for ($i = $headerIdx + 1; $i < count($raw); $i++) {
            $assoc = [];
            foreach ($headers as $col => $header) {
                if ($header === null || $header === '') continue;
                $assoc[(string)$header] = $raw[$i][$col] ?? null;
            }
            if (!empty(array_filter($assoc, fn($v) => $v !== null && $v !== ''))) {
                $jsonRows[] = $assoc;
            }
        }

        return $jsonRows;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Lecture sécurisée d'une cellule
    // ─────────────────────────────────────────────────────────────────────────

    private function getCellValue(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell): mixed
    {
        try {
            $value = $cell->getValue();
            if ($value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
                return $value->getPlainText();
            }
            if (is_string($value) && str_starts_with($value, '=')) {
                try {
                    $calc = $cell->getCalculatedValue();
                    if ($calc instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) return $calc->getPlainText();
                    return is_scalar($calc) ? $calc : null;
                } catch (\Throwable) { return null; }
            }
            return is_scalar($value) ? $value : null;
        } catch (\Throwable) { return null; }
    }

    private function toFloat(mixed $v): ?float
    {
        if ($v === null || $v === '') return null;
        $c = preg_replace('/[^\d.,\-]/', '', str_replace([' ', "\xc2\xa0"], '', (string)$v));
        $c = str_replace(',', '.', $c);
        return is_numeric($c) ? (float)$c : null;
    }
}
