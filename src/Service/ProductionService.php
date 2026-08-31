<?php

namespace App\Service;

/**
 * ProductionService – Analyse production LEAR
 *
 * Hall 1 : lignes principales uniquement (Cost center SHB-xxx)
 * Hall 2 : TOUTES les lignes (main + sous-lignes détail Crimp Tools, etc.)
 *
 * Formule : A_PPH = 3600 / A_Cycle_time  (ou valeur lue depuis le fichier)
 */
class ProductionService
{
    // ─────────────────────────────────────────────────────────────────────────
    //  Détection colonnes (format feuille unique générique)
    // ─────────────────────────────────────────────────────────────────────────

    public function detectColumns(array $headers): array
    {
        $map = ['process'=>null,'costcenter'=>null,'machines'=>null,'qty'=>null,'cycletime'=>null];
        foreach ($headers as $h) {
            $l = strtolower(trim((string)$h));
            if (!$map['cycletime']  && (str_contains($l,'cycle') || str_contains($l,'takt')))         $map['cycletime']  = $h;
            if (!$map['process']    && str_contains($l,'process'))                                     $map['process']    = $h;
            if (!$map['costcenter'] && (str_contains($l,'cost') || str_contains($l,'work ctr')))       $map['costcenter'] = $h;
            if (!$map['machines']   && str_contains($l,'machine'))                                     $map['machines']   = $h;
            if (!$map['qty']        && (str_contains($l,'qty') || str_contains($l,'quant')))           $map['qty']        = $h;
        }
        return $map;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Point d'entrée
    // ─────────────────────────────────────────────────────────────────────────

    public function analyze(array $fileData, array $map): array
    {
        if ($fileData['isSummary'] ?? false) {
            return $this->analyzeSummarySheets($fileData);
        }
        return $this->analyzeGeneric($fileData, $map);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  FORMAT LEAR : Summary_ Hall 1 + Hall 2
    //
    //  Hall 1 → lignes SHB-xxx uniquement (22 processus principaux)
    //  Hall 2 → toutes les lignes avec cycle time valide (détail inclus)
    // ─────────────────────────────────────────────────────────────────────────

    private function analyzeSummarySheets(array $fileData): array
    {
        $allHalls = [];

        foreach ($fileData['sheetNames'] as $sheetName) {
            $rows = $fileData['sheets'][$sheetName] ?? [];
            if (empty($rows)) continue;

            $hallNum   = $this->detectHallNumber($sheetName);
            $processes = [];
            $idx       = 1;
            $seen      = [];

            foreach ($rows as $row) {
                $process = trim((string)($row['Process'] ?? ''));
                if ($process === '') continue;

                $ct = $this->toFloat($row['A_Cycle time'] ?? null);
                if ($ct === null || $ct <= 0) continue;

                $cc = trim((string)($row['Cost center'] ?? ''));

                // Hall 1 : seulement lignes principales SHB-xxx, dédupliquées
                if ($hallNum === 1) {
                    if (!preg_match('/^SHB-/i', $cc)) continue;
                    $key = strtolower($process . '|' . $cc);
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;
                }
                // Hall 2 : toutes les lignes (main + sous-lignes détail)

                $aPphRaw = $this->toFloat($row['A_PPH'] ?? null);
                $aPph    = ($aPphRaw !== null && $aPphRaw > 0)
                    ? (int) round($aPphRaw)
                    : (int) round(3600 / $ct);

                $machines = (int) round($this->toFloat($row['N of machines'] ?? null) ?? 0);
                $qty      = (int) round($this->toFloat($row['Qty of parts']  ?? null) ?? 0);
                $isMain   = (bool) preg_match('/^SHB-/i', $cc);

                $processes[] = [
                    'index'      => $idx++,
                    'process'    => $process,
                    'costcenter' => $cc !== '' ? $cc : '-',
                    'machines'   => $machines,
                    'qty'        => $qty,
                    'cycle_time' => $ct,
                    'a_pph'      => $aPph,
                    'sheet'      => $sheetName,
                    'is_main'    => $isMain,
                    'hall'       => $hallNum,
                ];
            }

            if (!empty($processes)) {
                $allHalls[$sheetName] = [
                    'hall'      => $hallNum,
                    'name'      => trim($sheetName),
                    'label'     => 'Capacity _ Hall ' . $hallNum,
                    'processes' => $processes,
                ];
            }
        }

        if (empty($allHalls)) {
            throw new \RuntimeException('Aucune feuille Summary valide trouvée avec une colonne "A_Cycle time".');
        }

        // Trie les halls : Hall 1 toujours en premier
        uksort($allHalls, function($a, $b) {
            $ha = str_contains(strtolower($a), 'hall 2') ? 2 : 1;
            $hb = str_contains(strtolower($b), 'hall 2') ? 2 : 1;
            return $ha - $hb;
        });

        // Hall 1 seul pour les KPIs/charts globaux (données propres)
        $hall1 = null;
        foreach ($allHalls as $hall) {
            if ($hall['hall'] === 1) { $hall1 = $hall; break; }
        }
        $kpiProcesses = $hall1 ? $hall1['processes'] : array_values($allHalls)[0]['processes'];

        // Tous les processus de toutes les halls pour le résumé
        $allProcesses = [];
        foreach ($allHalls as $hall) {
            foreach ($hall['processes'] as $p) {
                $allProcesses[] = $p;
            }
        }

        return [
            'summary'    => $this->buildSummary($kpiProcesses, $fileData['fileName']),
            'processes'  => $kpiProcesses,
            'halls'      => array_values($allHalls),   // indexed array — ordre garanti
            'kpis'       => $this->buildKpis($kpiProcesses),
            'charts'     => $this->buildCharts($kpiProcesses),
            'columnMap'  => [],
            'multiSheet' => count($allHalls) > 1,
        ];
    }

    private function detectHallNumber(string $name): int
    {
        $l = strtolower($name);
        if (str_contains($l, 'hall 2') || str_contains($l, 'hall2')) return 2;
        return 1;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  FORMAT générique (feuille unique)
    // ─────────────────────────────────────────────────────────────────────────

    private function analyzeGeneric(array $fileData, array $map): array
    {
        $sheetRows = [];
        foreach ($fileData['sheetNames'] as $sn) {
            $r = $fileData['sheets'][$sn] ?? [];
            if (!empty($r)) { $sheetRows = $r; break; }
        }

        if (empty($sheetRows)) throw new \RuntimeException('Le fichier est vide.');
        if (!$map['cycletime']) throw new \RuntimeException(
            'Colonne Cycle Time introuvable. Colonnes : ' . implode(', ', $fileData['columns'])
        );

        $processes = [];
        foreach ($sheetRows as $i => $row) {
            $ct = $this->toFloat($row[$map['cycletime']] ?? null);
            if ($ct === null || $ct <= 0) continue;
            $processes[] = [
                'index'      => $i + 1,
                'process'    => $map['process']    ? trim((string)($row[$map['process']]    ?? '')) : 'Process '.($i+1),
                'costcenter' => $map['costcenter'] ? trim((string)($row[$map['costcenter']] ?? '')) : '-',
                'machines'   => $map['machines']   ? (int)round($this->toFloat($row[$map['machines']] ?? 0) ?? 0) : 0,
                'qty'        => $map['qty']        ? (int)round($this->toFloat($row[$map['qty']]   ?? 0) ?? 0) : 0,
                'cycle_time' => $ct,
                'a_pph'      => (int) round(3600 / $ct),
                'sheet'      => '',
                'is_main'    => true,
                'hall'       => 1,
            ];
        }

        if (empty($processes)) throw new \RuntimeException('Aucune ligne valide.');

        return [
            'summary'    => $this->buildSummary($processes, $fileData['fileName']),
            'processes'  => $processes,
            'halls'      => [],
            'kpis'       => $this->buildKpis($processes),
            'charts'     => $this->buildCharts($processes),
            'columnMap'  => $map,
            'multiSheet' => false,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Résumé, KPIs, Charts
    // ─────────────────────────────────────────────────────────────────────────

    private function buildSummary(array $rows, string $fileName): string
    {
        $nb   = count($rows);
        if ($nb === 0) return '';
        $pphs = array_column($rows, 'a_pph');
        $avg  = (int) round(array_sum($pphs) / $nb);
        return sprintf('"%s" — %d processus | A_PPH moyen : %d | max : %d | min : %d pcs/h',
            $fileName, $nb, $avg, max($pphs), min($pphs));
    }

    private function buildKpis(array $rows): array
    {
        $nb     = count($rows);
        if ($nb === 0) return [];
        $pphs   = array_column($rows, 'a_pph');
        $cts    = array_column($rows, 'cycle_time');
        $mach   = array_column($rows, 'machines');
        $qtys   = array_column($rows, 'qty');
        $avg    = (int) round(array_sum($pphs) / $nb);
        $avgCt  = round(array_sum($cts) / $nb, 1);
        $maxIdx = (int) array_search(max($pphs), $pphs);
        $minIdx = (int) array_search(min($pphs), $pphs);

        return [
            ['label'=>'Processus',        'value'=>$nb,              'unit'=>'types',   'icon'=>'fa-gears',          'color'=>'#1A3A5C'],
            ['label'=>'A_PPH moyen',      'value'=>$avg,             'unit'=>'pcs/h',   'icon'=>'fa-chart-line',     'color'=>'#D0021B'],
            ['label'=>'A_PPH maximum',    'value'=>max($pphs),       'unit'=>$rows[$maxIdx]['process'], 'icon'=>'fa-arrow-trend-up',  'color'=>'#2E7D32'],
            ['label'=>'A_PPH minimum',    'value'=>min($pphs),       'unit'=>$rows[$minIdx]['process'], 'icon'=>'fa-arrow-trend-down','color'=>'#E65100'],
            ['label'=>'Cycle time moyen', 'value'=>$avgCt,           'unit'=>'secondes','icon'=>'fa-clock',          'color'=>'#6C3FA0'],
            ['label'=>'Total machines',   'value'=>array_sum($mach), 'unit'=>'machines','icon'=>'fa-industry',       'color'=>'#424242'],
            ['label'=>'Total Qty parts',  'value'=>array_sum($qtys), 'unit'=>'pièces',  'icon'=>'fa-box',            'color'=>'#424242'],
        ];
    }

    private function buildCharts(array $rows): array
    {
        $labels = array_column($rows, 'process');
        $pphs   = array_column($rows, 'a_pph');
        $cts    = array_column($rows, 'cycle_time');
        $mach   = array_column($rows, 'machines');
        $qtys   = array_column($rows, 'qty');

        $maxPph = max($pphs) ?: 1;
        $colors = array_map(
            fn($p) => $p >= $maxPph * 0.7 ? '#2E7D32' : ($p >= $maxPph * 0.4 ? '#D0021B' : '#E65100'),
            $pphs
        );

        return [
            ['id'=>'chart_pph','type'=>'bar','title'=>'A_PPH par processus','description'=>'A_PPH = 3600 ÷ A_Cycle_time',
             'labels'=>$labels,'datasets'=>[['label'=>'A_PPH (pcs/h)','data'=>$pphs,'backgroundColor'=>$colors,'borderColor'=>'#A50116','borderWidth'=>1]]],
            ['id'=>'chart_ct','type'=>'bar','title'=>'A_Cycle Time (s)','description'=>'Plus bas = meilleure cadence',
             'labels'=>$labels,'datasets'=>[['label'=>'Cycle Time (s)','data'=>$cts,'backgroundColor'=>'#90A4AE','borderColor'=>'#607D8B','borderWidth'=>1]]],
            ['id'=>'chart_machines','type'=>'bar','title'=>'N of machines','description'=>'',
             'labels'=>$labels,'datasets'=>[['label'=>'Machines','data'=>$mach,'backgroundColor'=>'#1565C0','borderColor'=>'#0D47A1','borderWidth'=>1]]],
            ['id'=>'chart_pph_line','type'=>'line','title'=>'Tendance A_PPH','description'=>'',
             'labels'=>$labels,'datasets'=>[['label'=>'A_PPH','data'=>$pphs,'borderColor'=>'#D0021B','backgroundColor'=>'rgba(208,2,27,0.08)','fill'=>true,'tension'=>0.35,'pointRadius'=>5,'pointBackgroundColor'=>'#D0021B']]],
        ];
    }

    private function toFloat(mixed $v): ?float
    {
        if ($v === null || $v === '') return null;
        $c = preg_replace('/[^\d.,\-]/', '', str_replace([' ', "\xc2\xa0"], '', (string)$v));
        $c = str_replace(',', '.', $c);
        return is_numeric($c) ? (float)$c : null;
    }
}