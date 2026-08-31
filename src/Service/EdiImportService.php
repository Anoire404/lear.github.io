<?php

namespace App\Service;

use App\Entity\EdiLine;
use App\Entity\EdiWeeklyQuantity;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Importe le fichier EDI LEAR.
 *
 * Structure réelle (vérifiée sur le fichier "EDI S2C SINUS") :
 *   La feuille peut s'appeler "EDI", "Feuil3", ou n'importe quoi.
 *   On détecte automatiquement la bonne feuille et les bonnes colonnes.
 *
 *   Ligne d'en-tête (cherchée dynamiquement) :
 *     col vide | Material | projects name | Customer name | Planner | Backlog | 202630 … 202642 | moyenne
 *
 *   La colonne "Material" est identifiée par le mot "material" (insensible casse).
 *   Les colonnes semaine sont identifiées par le format YYYYWW (6 chiffres commençant par 20).
 *   La dernière colonne (moyenne flottante) est ignorée automatiquement.
 */
class EdiImportService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function import(string $filePath): array
    {
        $spreadsheet = IOFactory::load($filePath);

        // ── 1. Trouve la bonne feuille ────────────────────────────────────────
        // Priorité : feuille nommée "edi*" → sinon la première feuille avec données
        $sheet = null;
        $sheetNames = $spreadsheet->getSheetNames();

        foreach ($sheetNames as $name) {
            if (str_starts_with(strtolower(trim($name)), 'edi')) {
                $sheet = $spreadsheet->getSheetByName($name);
                break;
            }
        }

        // Si pas de feuille "edi*", prend la première qui contient le mot "material"
        if (!$sheet) {
            foreach ($sheetNames as $name) {
                $candidate = $spreadsheet->getSheetByName($name);
                $rows      = $candidate->toArray(null, true, true, true);
                foreach (array_slice($rows, 0, 5, true) as $row) {
                    foreach ($row as $cell) {
                        if (str_contains(strtolower(trim((string)$cell)), 'material')) {
                            $sheet = $candidate;
                            break 3;
                        }
                    }
                }
            }
        }

        // Dernier recours : première feuille
        if (!$sheet) {
            $sheet = $spreadsheet->getSheet(0);
        }

        if (!$sheet) {
            throw new \RuntimeException(
                'Impossible de trouver une feuille EDI valide. Feuilles : ' . implode(', ', $sheetNames)
            );
        }

        $rows = $sheet->toArray(null, true, true, true);

        // ── 2. Trouve la ligne d'en-têtes et les colonnes ─────────────────────
        $headerRow  = null;
        $materialCol = null;
        $projectCol  = null;
        $customerCol = null;
        $plannerCol  = null;
        $backlogCol  = null;
        $weekCols    = [];   // col => weekNumber (int)

        foreach ($rows as $rowNum => $row) {
            $hasMaterial = false;
            $tempMat = $tempProj = $tempCust = $tempPlan = $tempBack = null;
            $tempWeeks = [];

            foreach ($row as $col => $cell) {
                $val  = trim((string)$cell);
                $low  = strtolower($val);

                if (!$hasMaterial && str_contains($low, 'material')) {
                    $hasMaterial = true;
                    $tempMat     = $col;
                }
                if (str_contains($low, 'project')) $tempProj = $col;
                if (str_contains($low, 'customer')) $tempCust = $col;
                if (str_contains($low, 'planner'))  $tempPlan = $col;
                if (str_contains($low, 'backlog'))  $tempBack = $col;

                // Semaine : 6 chiffres commençant par 20 (ex: 202630)
                if (preg_match('/^(20\d{4})$/', $val, $m)) {
                    $tempWeeks[$col] = (int)$m[1];
                }
            }

            if ($hasMaterial && !empty($tempWeeks)) {
                $headerRow   = $rowNum;
                $materialCol = $tempMat;
                $projectCol  = $tempProj;
                $customerCol = $tempCust;
                $plannerCol  = $tempPlan;
                $backlogCol  = $tempBack;
                $weekCols    = $tempWeeks;
                break;
            }
        }

        if ($headerRow === null || empty($weekCols)) {
            // Fallback : cherche juste les colonnes semaine sans Material
            foreach ($rows as $rowNum => $row) {
                foreach ($row as $col => $cell) {
                    $val = trim((string)$cell);
                    if (preg_match('/^(20\d{4})$/', $val, $m)) {
                        $weekCols[$col] = (int)$m[1];
                    }
                }
                if (!empty($weekCols)) { $headerRow = $rowNum; break; }
            }

            if (empty($weekCols)) {
                throw new \RuntimeException(
                    'Aucune colonne semaine (format YYYYWW) trouvée dans le fichier EDI. ' .
                    'Feuille utilisée : "' . $sheet->getTitle() . '"'
                );
            }

            // Cherche Material dans la même ligne d'en-tête
            $headerData = $rows[$headerRow] ?? [];
            foreach ($headerData as $col => $cell) {
                if (str_contains(strtolower(trim((string)$cell)), 'material')) {
                    $materialCol = $col;
                    break;
                }
            }

            // Si toujours pas de colonne material, cherche la 1ère colonne non-vide non-semaine
            if (!$materialCol) {
                foreach ($headerData as $col => $cell) {
                    $val = trim((string)$cell);
                    if ($val !== '' && !isset($weekCols[$col])) {
                        $materialCol = $col;
                        break;
                    }
                }
            }
        }

        // ── 3. Filtre : semaines réelles seulement ────────────────────────────
        $filteredWeekCols = $this->filterRealWeeks($rows, $weekCols, $headerRow);

        if (empty($filteredWeekCols)) {
            $filteredWeekCols = $weekCols; // fallback sans filtre
        }

        // ── 4. Purge et import ────────────────────────────────────────────────
        $this->em->createQuery('DELETE FROM App\Entity\EdiWeeklyQuantity')->execute();
        $this->em->createQuery('DELETE FROM App\Entity\EdiLine')->execute();

        $count   = 0;
        $skipped = 0;
        $weeks   = array_values($filteredWeekCols);

        foreach ($rows as $rowNum => $row) {
            if ($rowNum <= $headerRow) continue; // skip en-têtes

            // Colonne material
            $material = '';
            if ($materialCol) {
                $material = trim((string)($row[$materialCol] ?? ''));
            } else {
                // Prend la première cellule non-vide de la ligne
                foreach ($row as $cell) {
                    $v = trim((string)$cell);
                    if ($v !== '') { $material = $v; break; }
                }
            }

            if ($material === '') { $skipped++; continue; }

            // Ignore les erreurs d'Excel (#DIV/0!, #N/A) et les lignes de total/somme
            $lowMat = strtolower($material);
            if (str_starts_with($material, '#') || str_contains($lowMat, 'total') || str_contains($lowMat, 'somme') || str_contains($lowMat, 'grand')) {
                $skipped++;
                continue;
            }

            $ediLine = new EdiLine();
            $ediLine->setRootMaterial($material)
                    ->setProjectName($projectCol  ? ($row[$projectCol]  ?? null) : null)
                    ->setCustomerName($customerCol ? ($row[$customerCol] ?? null) : null)
                    ->setBacklog($backlogCol ? $this->toInt($row[$backlogCol] ?? 0) : 0)
                    ->setImportedAt(new \DateTimeImmutable());

            $this->em->persist($ediLine);
            $hasQty = false;

            foreach ($filteredWeekCols as $col => $week) {
                $qty = $this->toInt($row[$col] ?? 0);
                if ($qty <= 0) continue;

                $wq = new EdiWeeklyQuantity();
                $wq->setEdiLine($ediLine)
                   ->setWeek($week)
                   ->setQuantity($qty);
                $this->em->persist($wq);
                $hasQty = true;
            }

            if ($hasQty) $count++;
            else         $skipped++;

            if ($count % 200 === 0) {
                $this->em->flush();
                $this->em->clear();
            }
        }

        $this->em->flush();

        return [
            'imported'   => $count,
            'skipped'    => $skipped,
            'weeks'      => $weeks,
            'sheetUsed'  => $sheet->getTitle(),
        ];
    }

    /**
     * Filtre les colonnes semaine pour ne garder que les vraies semaines.
     * Ignore la dernière colonne (moyenne) et les doublons formule.
     */
    private function filterRealWeeks(array $rows, array $weekCols, int $headerRow): array
    {
        $sums      = [];
        $rowValues = [];

        foreach ($weekCols as $col => $week) {
            $sum  = 0;
            $vals = [];
            foreach ($rows as $rn => $row) {
                if ($rn <= $headerRow) continue;
                $v    = $this->toInt($row[$col] ?? 0);
                $sum += $v;
                $vals[] = $v;
            }
            $sums[$col]      = $sum;
            $rowValues[$col] = $vals;
        }

        $seenWeeks  = [];
        $seenHashes = [];
        $result     = [];

        foreach (array_keys($weekCols) as $col) {
            $week = $weekCols[$col];
            $sum  = $sums[$col];

            if ($sum === 0) continue;
            if (isset($seenWeeks[$week])) continue;

            $hash = md5(implode(',', $rowValues[$col]));
            if (isset($seenHashes[$hash])) continue;

            $seenWeeks[$week]  = true;
            $seenHashes[$hash] = true;
            $result[$col]      = $week;
        }

        return $result;
    }

    private function toInt(mixed $v): int
    {
        if ($v === null || $v === '') return 0;
        // Gère les formats : "1,500" "1 500" "1.500" → enlève séparateurs milliers
        $s = str_replace([' ', "\xc2\xa0"], '', (string)$v); // espaces normaux + insécables
        // Si contient virgule ET point → format "1,500.00" ou "1.500,00"
        if (str_contains($s, ',') && str_contains($s, '.')) {
            // Garde seulement les chiffres avant le dernier séparateur décimal
            $s = preg_replace('/[,.](?=\d{3})/', '', $s); // supprime séparateurs milliers
        }
        $s = str_replace(',', '.', $s);
        $c = preg_replace('/[^\d]/', '', explode('.', $s)[0]);
        return is_numeric($c) ? (int)$c : 0;
    }
}
