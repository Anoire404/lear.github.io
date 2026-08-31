<?php

namespace App\Service;

use App\Entity\RoutingStep;
use App\Service\CapacityCalculatorService;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Importe la feuille PPH + extrait N_machines depuis Summary_ Hall 1.
 *
 * Correspondance WorkCtr → NbMachines :
 *   Lue depuis la feuille Summary_ Hall 1, colonnes D (Cost center) et H (N of machines)
 *   Permet : Capacité = 112.5h × NbMachines
 */
class RoutingImportService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function import(string $filePath, ?string $summaryFilePath = null): array
    {
        $spreadsheet = IOFactory::load($filePath);

        // ── 1. Lit N_machines depuis Summary ────────────────────────────────
        // Priorité : fichier Summary séparé > feuille Summary dans le fichier ROUTING
        if ($summaryFilePath !== null) {
            $summarySpreadsheet = IOFactory::load($summaryFilePath);
            [$machinesByWorkCtr, $processByWorkCtr] = $this->readMachinesFromSummary($summarySpreadsheet);
        } else {
            // Essaie de trouver Summary dans le fichier ROUTING lui-même
            [$machinesByWorkCtr, $processByWorkCtr] = $this->readMachinesFromSummary($spreadsheet);
        }

        // ── 2. Cherche la feuille PPH ───────────────────────────────────────────
        $sheet = null;
        foreach ($spreadsheet->getSheetNames() as $name) {
            if (strtolower(trim($name)) === 'pph') {
                $sheet = $spreadsheet->getSheetByName($name);
                break;
            }
        }
        if (!$sheet) {
            throw new \RuntimeException('Feuille "PPH" introuvable dans le fichier ROUTING.');
        }

        $rows = $sheet->toArray(null, true, true, true);

        // Purge
        $this->em->createQuery('DELETE FROM App\Entity\RoutingStep')->execute();

        $count   = 0;
        $skipped = 0;

        foreach ($rows as $rowNum => $row) {
            if ($rowNum <= 2) continue; // skip headers

            $materialCode = trim((string)($row['B'] ?? ''));
            if ($materialCode === '') { $skipped++; continue; }

            $pph = $this->toFloat($row['F'] ?? null);
            if ($pph === null || $pph <= 0) { $skipped++; continue; }

            $workCtr    = trim((string)($row['J'] ?? ''));
            $nbMachines = $machinesByWorkCtr[$workCtr] ?? 1;

            // Nom du process : table officielle > Summary > ShortText PPH
            $shortTextPph     = trim((string)($row['I'] ?? ''));
            $processNameFinal = CapacityCalculatorService::PROCESS_MAPPING[$workCtr] ?? ($processByWorkCtr[$workCtr] ?? $shortTextPph);

            $step = new RoutingStep();
            $step->setMaterialCode($materialCode)
                 ->setRootMaterial($this->extractRoot($materialCode))
                 ->setOpAc(trim((string)($row['C'] ?? '')))
                 ->setOperationText($row['D'] ?? null)
                 ->setNbEmployees(max(1, (int)($row['E'] ?? 1)))
                 ->setPph($pph)
                 ->setShortText($processNameFinal)   // nom propre depuis Summary
                 ->setWorkCtr($workCtr)
                 ->setNbMachines($nbMachines)
                 ->setImportedAt(new \DateTimeImmutable());

            $this->em->persist($step);
            $count++;

            if ($count % 500 === 0) {
                $this->em->flush();
                $this->em->clear();
            }
        }

        $this->em->flush();

        return [
            'imported'         => $count,
            'skipped'          => $skipped,
            'machines_mapping' => $machinesByWorkCtr,
            'machines_found'   => count($machinesByWorkCtr),
        ];
    }

    /**
     * Met à jour uniquement nb_machines et short_text depuis un fichier Summary,
     * sans réimporter le ROUTING. Utile quand on a seulement le fichier Summary.
     */
    public function updateMachinesOnly(string $summaryFilePath): array
    {
        $spreadsheet = IOFactory::load($summaryFilePath);
        [$machinesByWorkCtr, $processByWorkCtr] = $this->readMachinesFromSummary($spreadsheet);

        if (empty($machinesByWorkCtr)) {
            throw new \RuntimeException(
                'Aucun process trouvé dans le fichier Summary. ' .
                'Vérifiez que la feuille contient les colonnes "Cost center", "N of machines" et "Process".'
            );
        }

        $updated = 0;
        foreach ($machinesByWorkCtr as $workCtr => $nb) {
            $processName = $processByWorkCtr[$workCtr] ?? null;

            // Met à jour tous les RoutingStep avec ce WorkCtr
            $qb = $this->em->createQueryBuilder()
                ->update('App\Entity\RoutingStep', 'r')
                ->set('r.nbMachines', ':nb')
                ->where('r.workCtr = :wc')
                ->setParameter('nb', $nb)
                ->setParameter('wc', $workCtr);

            if ($processName) {
                $qb->set('r.shortText', ':name')->setParameter('name', $processName);
            }

            $affected = $qb->getQuery()->execute();
            if ($affected > 0) $updated++;
        }

        $this->em->flush();

        return [
            'updated'  => $updated,
            'mapping'  => $machinesByWorkCtr,
        ];
    }

    /**
     * Lit la feuille Summary_ Hall 1 cellule par cellule.
     * Cherche : ligne d'en-têtes (contient "Cost center" + "N of machines")
     * Récupère aussi la colonne "Process" pour avoir le vrai nom du process.
     *
     * Returns: [
     *   ['SHB-SE01' => 18, ...],         // machines par WorkCtr
     *   ['SHB-SE01' => 'Sewing', ...]     // nom process par WorkCtr
     * ]
     */
    private function readMachinesFromSummary(\PhpOffice\PhpSpreadsheet\Spreadsheet $spreadsheet): array
    {
        $machinesMap = [];
        $processMap  = [];

        foreach ($spreadsheet->getSheetNames() as $name) {
            if (stripos($name, 'summary') === false) continue;

            $sheet      = $spreadsheet->getSheetByName($name);
            $highestRow = $sheet->getHighestRow();
            $highestCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString(
                $sheet->getHighestColumn()
            );

            $colCC      = null;
            $colMach    = null;
            $colProcess = null;
            $headerRow  = null;

            // Parcourt les premières lignes pour trouver les en-têtes
            for ($row = 1; $row <= min(25, $highestRow); $row++) {
                $tempCC   = null;
                $tempMach = null;
                $tempProc = null;
                $hasCost  = false;
                $hasMach  = false;

                for ($col = 1; $col <= $highestCol; $col++) {
                    $coord = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . $row;
                    if (!$sheet->cellExists($coord)) continue;

                    $v  = $this->getCellSafe($sheet->getCell($coord));
                    if ($v === null) continue;
                    $vl = strtolower(trim((string)$v));

                    if (str_contains($vl, 'cost') || str_contains($vl, 'work ctr')) {
                        $hasCost  = true;
                        $tempCC   = $col;
                    }
                    if (str_contains($vl, 'n of machine') || str_contains($vl, 'machine')) {
                        $hasMach  = true;
                        $tempMach = $col;
                    }
                    if ($vl === 'process' || str_contains($vl, 'process')) {
                        $tempProc = $col;
                    }
                }

                if ($hasCost && $hasMach) {
                    $colCC      = $tempCC;
                    $colMach    = $tempMach;
                    $colProcess = $tempProc;
                    $headerRow  = $row;
                    break;
                }
            }

            if ($headerRow === null || !$colCC || !$colMach) continue;

            // Lit les données après l'en-tête
            for ($row = $headerRow + 1; $row <= $highestRow; $row++) {
                $coordCC = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colCC) . $row;
                if (!$sheet->cellExists($coordCC)) continue;

                $cc = trim((string)$this->getCellSafe($sheet->getCell($coordCC)));
                if (!preg_match('/^SHB-/i', $cc)) continue;

                // N of machines
                $coordMach = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colMach) . $row;
                $machVal   = $sheet->cellExists($coordMach)
                    ? $this->getCellSafe($sheet->getCell($coordMach))
                    : null;
                $m = (int)round((float)$machVal);
                if ($m > 0) {
                    $machinesMap[$cc] = max($machinesMap[$cc] ?? 0, $m);
                }

                // Nom du process
                if ($colProcess) {
                    $coordProc = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colProcess) . $row;
                    if ($sheet->cellExists($coordProc)) {
                        $procName = trim((string)$this->getCellSafe($sheet->getCell($coordProc)));
                        if ($procName !== '' && !isset($processMap[$cc])) {
                            $processMap[$cc] = $procName;
                        }
                    }
                }
            }
        }

        return [$machinesMap, $processMap];
    }

    private function getCellSafe(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell): mixed
    {
        try {
            $v = $cell->getValue();
            if ($v instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) return $v->getPlainText();
            if (is_string($v) && str_starts_with($v, '=')) {
                try { $v = $cell->getCalculatedValue(); } catch (\Throwable) { return null; }
                if ($v instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) return $v->getPlainText();
            }
            return is_scalar($v) ? $v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Extrait rootMaterial : 1000863018/S11Q → 1000863018/S11
     */
    private function extractRoot(string $code): string
    {
        if (preg_match('/^(.*\/S\d+)[A-Z]$/', $code, $m)) {
            return $m[1];
        }
        return $code;
    }

    private function toFloat(mixed $v): ?float
    {
        if ($v === null || $v === '') return null;
        $c = preg_replace('/[^\d.,\-]/', '', str_replace(' ', '', (string)$v));
        $c = str_replace(',', '.', $c);
        return is_numeric($c) ? (float)$c : null;
    }
}
