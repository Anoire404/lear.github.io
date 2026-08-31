<?php

namespace App\Command;

use App\Service\CapacityCalculatorService;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:export-process-articles-xlsx')]
class ExportProcessArticlesXlsxCommand extends Command
{
    public function __construct(
        private readonly CapacityCalculatorService $calc,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('work_ctr', InputArgument::REQUIRED)
            ->addArgument('week', InputArgument::REQUIRED)
            ->addArgument('output_path', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $targetWc   = $input->getArgument('work_ctr');
        $week       = (int)$input->getArgument('week');
        $outputPath = $input->getArgument('output_path');

        $ref = new \ReflectionClass($this->calc);
        $loadStructure = $ref->getMethod('loadStructureIndex');
        $loadStructure->setAccessible(true);
        $loadRouting = $ref->getMethod('loadRoutingIndex');
        $loadRouting->setAccessible(true);
        $getAllSteps = $ref->getMethod('getAllStepsForFg');
        $getAllSteps->setAccessible(true);
        $resolveWc = $ref->getMethod('resolveTargetWorkCtr');
        $resolveWc->setAccessible(true);

        $conn = $this->em->getConnection();
        $structureIndex = $loadStructure->invoke($this->calc, $conn);
        $routingByMaterial = $loadRouting->invoke($this->calc, $conn);

        $ediRows = $conn->fetchAllAssociative("SELECT material, w{$week} as qty FROM edi WHERE w{$week} > 0");

        $byMaterial = [];
        foreach ($ediRows as $row) {
            $material = trim((string)$row['material']);
            $qty = (int)$row['qty'];
            if ($material === '' || $qty <= 0) continue;

            $steps = $getAllSteps->invoke($this->calc, $material, $structureIndex, $routingByMaterial);
            foreach ($steps as $step) {
                $wc = $resolveWc->invoke($this->calc, $step);
                if ($wc !== $targetWc) continue;

                $pph = (float)$step['pph'];
                if ($pph <= 0) continue;
                $emp = max(1, (int)($step['nb_employees'] ?? 1));
                $hours = $qty / $pph;

                if (!isset($byMaterial[$material])) {
                    $byMaterial[$material] = ['qty' => $qty, 'heures' => 0.0, 'nb_employees_max' => 0];
                }
                $byMaterial[$material]['heures'] += $hours;
                $byMaterial[$material]['nb_employees_max'] = max($byMaterial[$material]['nb_employees_max'], $emp);
            }
        }

        uasort($byMaterial, fn($a, $b) => $b['heures'] <=> $a['heures']);

        $processName = CapacityCalculatorService::PROCESS_MAPPING[$targetWc] ?? $targetWc;
        $totalHeures = 0.0;
        $totalEmpHeures = 0.0;
        foreach ($byMaterial as $d) {
            $totalHeures += $d['heures'];
            $totalEmpHeures += $d['heures'] * $d['nb_employees_max'];
        }
        $nbEmployeesNeeded = (int)ceil($totalEmpHeures / 37.5);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('S' . $week);

        $sheet->setCellValue('A1', $processName . ' — Semaine S' . $week);
        $sheet->mergeCells('A1:D1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13)->getColor()->setRGB('D0021B');

        $headers = ['Article', 'Quantite', 'Heures', 'Nb_employes_operation'];
        $col = 'A';
        foreach ($headers as $h) {
            $sheet->setCellValue($col . '3', $h);
            $col++;
        }
        $sheet->getStyle('A3:D3')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A3:D3')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1A3A5C');
        $sheet->getStyle('A3:D3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $row = 4;
        foreach ($byMaterial as $material => $d) {
            $sheet->setCellValue('A' . $row, $material);
            $sheet->setCellValue('B' . $row, $d['qty']);
            $sheet->setCellValue('C' . $row, round($d['heures'], 2));
            $sheet->setCellValue('D' . $row, $d['nb_employees_max']);
            if ($row % 2 === 0) {
                $sheet->getStyle('A' . $row . ':D' . $row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F5F5F5');
            }
            $row++;
        }

        $row++;
        $sheet->setCellValue('A' . $row, 'TOTAL');
        $sheet->setCellValue('B' . $row, count($byMaterial) . ' articles');
        $sheet->setCellValue('C' . $row, round($totalHeures, 2));
        $sheet->getStyle('A' . $row . ':D' . $row)->getFont()->setBold(true);
        $row++;
        $sheet->setCellValue('A' . $row, 'Employes necessaires (semaine)');
        $sheet->setCellValue('D' . $row, $nbEmployeesNeeded);
        $sheet->getStyle('A' . $row . ':D' . $row)->getFont()->setBold(true);
        $sheet->getStyle('D' . $row)->getFont()->getColor()->setRGB('D0021B');

        $sheet->getStyle('A3:D' . ($row))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        foreach (['A', 'B', 'C', 'D'] as $c) {
            $sheet->getColumnDimension($c)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($outputPath);

        $output->writeln('Fichier Excel écrit : ' . $outputPath . ' (' . count($byMaterial) . ' articles)');

        return Command::SUCCESS;
    }
}
