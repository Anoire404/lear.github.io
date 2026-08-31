<?php

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Importe le fichier de prix (export SAP) dans la table `prix_par_piece`.
 *
 * Ne garde que 2 colonnes du fichier source : Material et Amount (prix unitaire).
 * La feuille et la position des colonnes sont détectées automatiquement en
 * cherchant la ligne d'en-tête contenant "Material" et "Amount".
 */
class PricePerPieceImportService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function import(string $filePath): array
    {
        $spreadsheet = IOFactory::load($filePath);

        // ── 1. Trouve la feuille + ligne d'en-tête avec "Material" et "Amount" ──
        $sheet       = null;
        $headerRow   = null;
        $materialCol = null;
        $amountCol   = null;

        foreach ($spreadsheet->getSheetNames() as $name) {
            $candidate = $spreadsheet->getSheetByName($name);
            $rows      = $candidate->toArray(null, true, true, false);

            foreach (array_slice($rows, 0, 10, true) as $rowNum => $row) {
                $tmpMat = null;
                $tmpAmt = null;
                foreach ($row as $col => $cell) {
                    $val = strtolower(trim((string)$cell));
                    if ($val === 'material') $tmpMat = $col;
                    if ($val === 'amount')   $tmpAmt = $col;
                }
                if ($tmpMat !== null && $tmpAmt !== null) {
                    $sheet       = $candidate;
                    $headerRow   = $rowNum;
                    $materialCol = $tmpMat;
                    $amountCol   = $tmpAmt;
                    break 2;
                }
            }
        }

        if ($sheet === null || $headerRow === null) {
            throw new \RuntimeException(
                'Colonnes "Material" et "Amount" introuvables dans le fichier de prix.'
            );
        }

        $rows = $sheet->toArray(null, true, true, false);

        // ── 2. Recrée la table `prix_par_piece` ──────────────────────────────
        $conn = $this->em->getConnection();
        $conn->executeStatement('DROP TABLE IF EXISTS prix_par_piece');
        $conn->executeStatement("
            CREATE TABLE prix_par_piece (
              id       INT AUTO_INCREMENT NOT NULL,
              material VARCHAR(100) NOT NULL,
              amount   DECIMAL(12,2) NOT NULL,
              PRIMARY KEY (id),
              INDEX idx_prix_material (material)
            ) DEFAULT CHARACTER SET utf8mb4
        ");

        // ── 3. Import ligne par ligne ─────────────────────────────────────────
        $count            = 0;
        $skippedNoMaterial = 0;
        $skippedNoAmount   = 0;
        $samplesNoAmount   = [];

        foreach ($rows as $rowNum => $row) {
            if ($rowNum <= $headerRow) continue;

            $material = trim((string)($row[$materialCol] ?? ''));
            if ($material === '') { $skippedNoMaterial++; continue; }

            $amount = $this->toFloat($row[$amountCol] ?? null);
            if ($amount === null) {
                $skippedNoAmount++;
                if (count($samplesNoAmount) < 10) {
                    $samplesNoAmount[] = [
                        'row'      => $rowNum,
                        'material' => $material,
                        'raw'      => (string)($row[$amountCol] ?? ''),
                    ];
                }
                continue;
            }

            $conn->executeStatement(
                'INSERT INTO prix_par_piece (material, amount) VALUES (?, ?)',
                [$material, $amount]
            );
            $count++;
        }

        $this->em->clear();

        return [
            'imported'            => $count,
            'skipped'             => $skippedNoMaterial + $skippedNoAmount,
            'skipped_no_material' => $skippedNoMaterial,
            'skipped_no_amount'   => $skippedNoAmount,
            'samples_no_amount'   => $samplesNoAmount,
            'sheet_used'          => $sheet->getTitle(),
            'total_rows_in_sheet' => count($rows) - $headerRow,
        ];
    }

    private function toFloat(mixed $v): ?float
    {
        if ($v === null || $v === '') return null;

        // Valeur numérique brute (cas normal avec formatData=false) : pas de parsing à faire.
        if (is_int($v) || is_float($v)) return (float)$v;

        // Repli pour une cellule stockée en texte (formats mixtes possibles selon la ligne).
        $s = str_replace([' ', "\xc2\xa0"], '', (string)$v);
        if (str_contains($s, ',') && str_contains($s, '.')) {
            // Les deux séparateurs présents : la virgule est celui des milliers (ex: "3,705.00").
            $s = str_replace(',', '', $s);
        } else {
            // Seule la virgule est présente : c'est la décimale (format français, ex: "51,35").
            $s = str_replace(',', '.', $s);
        }

        return is_numeric($s) ? (float)$s : null;
    }
}
