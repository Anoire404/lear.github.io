<?php

namespace App\Service;

/**
 * AnalysisService - Analyse complète des données Excel en PHP pur
 * Remplace Gemini AI : calcule KPIs, génère graphiques, insights, anomalies
 */
class AnalysisService
{
    /**
     * Point d'entrée principal : analyse les deux fichiers et retourne
     * la même structure JSON qu'attendait Gemini
     */
    public function analyze(array $data1, array $data2): array
    {
        $rows1 = $this->getRows($data1);
        $rows2 = $this->getRows($data2);
        $cols1 = $data1['columns'] ?? [];
        $cols2 = $data2['columns'] ?? [];
        $stats1 = $data1['stats'] ?? [];
        $stats2 = $data2['stats'] ?? [];

        return [
            'summary'   => $this->buildSummary($data1, $data2, $stats1, $stats2),
            'kpis'      => $this->buildKpis($data1, $data2, $stats1, $stats2),
            'charts'    => $this->buildCharts($rows1, $rows2, $cols1, $cols2, $data1, $data2),
            'insights'  => $this->buildInsights($stats1, $stats2, $data1, $data2),
            'anomalies' => $this->buildAnomalies($rows1, $rows2, $stats1, $stats2, $data1, $data2),
        ];
    }

    // ── Résumé ────────────────────────────────────────────────────────────────

    private function buildSummary(array $d1, array $d2, array $s1, array $s2): string
    {
        $total = ($s1['totalRows'] ?? 0) + ($s2['totalRows'] ?? 0);
        $cols  = ($s1['totalColumns'] ?? 0) + ($s2['totalColumns'] ?? 0);
        $miss  = ($s1['missingValues'] ?? 0) + ($s2['missingValues'] ?? 0);
        $dups  = ($s1['duplicates'] ?? 0) + ($s2['duplicates'] ?? 0);

        return sprintf(
            'Analyse de "%s" (%d lignes, %d colonnes) et "%s" (%d lignes, %d colonnes). ' .
            'Total combiné : %d lignes, %d colonnes. Valeurs manquantes : %d. Doublons : %d.',
            $d1['fileName'], $s1['totalRows'] ?? 0, $s1['totalColumns'] ?? 0,
            $d2['fileName'], $s2['totalRows'] ?? 0, $s2['totalColumns'] ?? 0,
            $total, $cols, $miss, $dups
        );
    }

    // ── KPIs ──────────────────────────────────────────────────────────────────

    private function buildKpis(array $d1, array $d2, array $s1, array $s2): array
    {
        $kpis = [];

        // Lignes fichier 1
        $kpis[] = [
            'label'      => 'Lignes — ' . $d1['fileName'],
            'value'      => number_format($s1['totalRows'] ?? 0, 0, ',', ' '),
            'unit'       => 'lignes',
            'icon'       => 'fa-table',
            'color'      => '#D0021B',
            'trend'      => 'stable',
            'trendValue' => '',
        ];

        // Lignes fichier 2
        $kpis[] = [
            'label'      => 'Lignes — ' . $d2['fileName'],
            'value'      => number_format($s2['totalRows'] ?? 0, 0, ',', ' '),
            'unit'       => 'lignes',
            'icon'       => 'fa-table',
            'color'      => '#424242',
            'trend'      => 'stable',
            'trendValue' => '',
        ];

        // Total colonnes
        $kpis[] = [
            'label'      => 'Colonnes (fichier 1)',
            'value'      => $s1['totalColumns'] ?? 0,
            'unit'       => 'colonnes',
            'icon'       => 'fa-columns',
            'color'      => '#D0021B',
            'trend'      => 'stable',
            'trendValue' => '',
        ];

        $kpis[] = [
            'label'      => 'Colonnes (fichier 2)',
            'value'      => $s2['totalColumns'] ?? 0,
            'unit'       => 'colonnes',
            'icon'       => 'fa-columns',
            'color'      => '#424242',
            'trend'      => 'stable',
            'trendValue' => '',
        ];

        // Valeurs manquantes
        $totalMissing = ($s1['missingValues'] ?? 0) + ($s2['missingValues'] ?? 0);
        $kpis[] = [
            'label'      => 'Valeurs manquantes',
            'value'      => $totalMissing,
            'unit'       => 'cellules vides',
            'icon'       => 'fa-circle-exclamation',
            'color'      => $totalMissing > 0 ? '#E65100' : '#2E7D32',
            'trend'      => $totalMissing > 0 ? 'down' : 'stable',
            'trendValue' => '',
        ];

        // Doublons
        $totalDups = ($s1['duplicates'] ?? 0) + ($s2['duplicates'] ?? 0);
        $kpis[] = [
            'label'      => 'Doublons détectés',
            'value'      => $totalDups,
            'unit'       => 'lignes dupliquées',
            'icon'       => 'fa-copy',
            'color'      => $totalDups > 0 ? '#E65100' : '#2E7D32',
            'trend'      => $totalDups > 0 ? 'down' : 'stable',
            'trendValue' => '',
        ];

        // KPIs numériques : sum/avg des colonnes numériques du fichier 1
        foreach ($s1['columnStats'] ?? [] as $col => $colStat) {
            if (($colStat['type'] ?? '') === 'numeric' && isset($colStat['sum'])) {
                $kpis[] = [
                    'label'      => 'Total ' . $col,
                    'value'      => number_format($colStat['sum'], 2, ',', ' '),
                    'unit'       => '',
                    'icon'       => 'fa-sigma',
                    'color'      => '#D0021B',
                    'trend'      => 'up',
                    'trendValue' => 'Moy: ' . number_format($colStat['avg'], 2, ',', ' '),
                ];
                if (count($kpis) >= 10) break; // Max 10 KPIs
            }
        }

        return $kpis;
    }

    // ── Graphiques ────────────────────────────────────────────────────────────

    private function buildCharts(
        array $rows1, array $rows2,
        array $cols1, array $cols2,
        array $data1, array $data2
    ): array {
        $charts = [];

        // ── Graphique 1 : Comparaison nombre de lignes (Bar) ─────────────────
        $charts[] = [
            'id'          => 'chart_rows',
            'type'        => 'bar',
            'title'       => 'Comparaison du volume de données',
            'description' => 'Nombre de lignes par fichier',
            'labels'      => [$data1['fileName'], $data2['fileName']],
            'datasets'    => [[
                'label'           => 'Nombre de lignes',
                'data'            => [$data1['rowCount'] ?? 0, $data2['rowCount'] ?? 0],
                'backgroundColor' => ['#D0021B', '#424242'],
                'borderColor'     => ['#A50116', '#212121'],
            ]],
        ];

        // ── Graphique 2 : Valeurs manquantes vs présentes (Doughnut) ─────────
        $totalCells1 = ($data1['stats']['totalRows'] ?? 0) * ($data1['stats']['totalColumns'] ?? 1);
        $missing1    = $data1['stats']['missingValues'] ?? 0;
        $present1    = max(0, $totalCells1 - $missing1);

        if ($totalCells1 > 0) {
            $charts[] = [
                'id'          => 'chart_quality_f1',
                'type'        => 'doughnut',
                'title'       => 'Qualité des données — ' . $data1['fileName'],
                'description' => 'Cellules remplies vs vides',
                'labels'      => ['Remplies', 'Manquantes'],
                'datasets'    => [[
                    'label'           => 'Cellules',
                    'data'            => [$present1, $missing1],
                    'backgroundColor' => ['#2E7D32', '#D0021B'],
                    'borderColor'     => ['#1B5E20', '#A50116'],
                ]],
            ];
        }

        // ── Graphique 3 : Colonnes numériques — Bar comparatif moyennes ───────
        $numericCols = $this->getCommonNumericCols(
            $data1['stats']['columnStats'] ?? [],
            $data2['stats']['columnStats'] ?? []
        );

        if (!empty($numericCols)) {
            $avgs1 = array_map(
                fn($c) => round($data1['stats']['columnStats'][$c]['avg'] ?? 0, 2),
                $numericCols
            );
            $avgs2 = array_map(
                fn($c) => round($data2['stats']['columnStats'][$c]['avg'] ?? 0, 2),
                $numericCols
            );

            $charts[] = [
                'id'          => 'chart_avg_compare',
                'type'        => 'bar',
                'title'       => 'Comparaison des moyennes',
                'description' => 'Moyennes des colonnes numériques communes',
                'labels'      => array_values($numericCols),
                'datasets'    => [
                    [
                        'label'           => $data1['fileName'],
                        'data'            => array_values($avgs1),
                        'backgroundColor' => '#D0021B',
                        'borderColor'     => '#A50116',
                    ],
                    [
                        'label'           => $data2['fileName'],
                        'data'            => array_values($avgs2),
                        'backgroundColor' => '#757575',
                        'borderColor'     => '#424242',
                    ],
                ],
            ];

            // ── Graphique 4 : Totaux — Bar ────────────────────────────────────
            $sums1 = array_map(
                fn($c) => round($data1['stats']['columnStats'][$c]['sum'] ?? 0, 2),
                $numericCols
            );
            $sums2 = array_map(
                fn($c) => round($data2['stats']['columnStats'][$c]['sum'] ?? 0, 2),
                $numericCols
            );

            $charts[] = [
                'id'          => 'chart_sum_compare',
                'type'        => 'horizontalBar',
                'title'       => 'Comparaison des totaux',
                'description' => 'Sommes des colonnes numériques',
                'labels'      => array_values($numericCols),
                'datasets'    => [
                    [
                        'label'           => $data1['fileName'],
                        'data'            => array_values($sums1),
                        'backgroundColor' => '#D0021B',
                        'borderColor'     => '#A50116',
                    ],
                    [
                        'label'           => $data2['fileName'],
                        'data'            => array_values($sums2),
                        'backgroundColor' => '#757575',
                        'borderColor'     => '#424242',
                    ],
                ],
            ];
        }

        // ── Graphique 5 : Répartition colonnes numériques vs texte (Pie) ──────
        $numCount1  = count(array_filter($data1['stats']['columnStats'] ?? [], fn($c) => $c['type'] === 'numeric'));
        $textCount1 = count(array_filter($data1['stats']['columnStats'] ?? [], fn($c) => $c['type'] === 'text'));
        if ($numCount1 + $textCount1 > 0) {
            $charts[] = [
                'id'          => 'chart_col_types',
                'type'        => 'pie',
                'title'       => 'Types de colonnes — ' . $data1['fileName'],
                'description' => 'Numériques vs Texte',
                'labels'      => ['Numériques', 'Texte'],
                'datasets'    => [[
                    'label'           => 'Colonnes',
                    'data'            => [$numCount1, $textCount1],
                    'backgroundColor' => ['#D0021B', '#9E9E9E'],
                    'borderColor'     => ['#A50116', '#757575'],
                ]],
            ];
        }

        // ── Graphique 6 : Valeurs uniques par colonne (Radar) ────────────────
        $colStats1 = $data1['stats']['columnStats'] ?? [];
        if (count($colStats1) >= 3) {
            $radarCols   = array_slice(array_keys($colStats1), 0, 6);
            $uniqueVals  = array_map(fn($c) => $colStats1[$c]['unique'] ?? 0, $radarCols);

            $charts[] = [
                'id'          => 'chart_unique',
                'type'        => 'radar',
                'title'       => 'Diversité des valeurs',
                'description' => 'Nombre de valeurs uniques par colonne',
                'labels'      => $radarCols,
                'datasets'    => [[
                    'label'           => 'Valeurs uniques',
                    'data'            => array_values($uniqueVals),
                    'backgroundColor' => 'rgba(208,2,27,0.2)',
                    'borderColor'     => '#D0021B',
                ]],
            ];
        }

        return $charts;
    }

    // ── Insights ──────────────────────────────────────────────────────────────

    private function buildInsights(array $s1, array $s2, array $d1, array $d2): array
    {
        $insights = [];

        // Volume
        $ratio = ($s2['totalRows'] ?? 0) > 0
            ? round(($s1['totalRows'] ?? 0) / ($s2['totalRows']), 2)
            : 0;

        if ($ratio > 1.5) {
            $insights[] = [
                'title'       => 'Volume déséquilibré',
                'description' => sprintf('%s contient %.1fx plus de lignes que %s.', $d1['fileName'], $ratio, $d2['fileName']),
                'type'        => 'warning',
                'icon'        => 'fa-scale-unbalanced',
            ];
        } elseif ($ratio > 0) {
            $insights[] = [
                'title'       => 'Volumes similaires',
                'description' => sprintf('Les deux fichiers ont des volumes comparables (%d vs %d lignes).', $s1['totalRows'] ?? 0, $s2['totalRows'] ?? 0),
                'type'        => 'success',
                'icon'        => 'fa-check-circle',
            ];
        }

        // Qualité données
        $totalCells = (($s1['totalRows'] ?? 0) * ($s1['totalColumns'] ?? 1))
                    + (($s2['totalRows'] ?? 0) * ($s2['totalColumns'] ?? 1));
        $totalMiss  = ($s1['missingValues'] ?? 0) + ($s2['missingValues'] ?? 0);
        $missRate   = $totalCells > 0 ? round($totalMiss / $totalCells * 100, 1) : 0;

        if ($missRate === 0.0) {
            $insights[] = [
                'title'       => 'Données complètes',
                'description' => 'Aucune valeur manquante détectée dans les deux fichiers.',
                'type'        => 'success',
                'icon'        => 'fa-circle-check',
            ];
        } elseif ($missRate < 5) {
            $insights[] = [
                'title'       => 'Qualité acceptable',
                'description' => sprintf('Taux de valeurs manquantes : %.1f%% — acceptable.', $missRate),
                'type'        => 'info',
                'icon'        => 'fa-info-circle',
            ];
        } else {
            $insights[] = [
                'title'       => 'Taux élevé de valeurs manquantes',
                'description' => sprintf('%.1f%% des cellules sont vides. Nettoyage recommandé.', $missRate),
                'type'        => 'danger',
                'icon'        => 'fa-triangle-exclamation',
            ];
        }

        // Doublons
        $totalDups = ($s1['duplicates'] ?? 0) + ($s2['duplicates'] ?? 0);
        if ($totalDups > 0) {
            $insights[] = [
                'title'       => 'Doublons présents',
                'description' => sprintf('%d ligne(s) en doublon détectée(s). Vérifiez vos données sources.', $totalDups),
                'type'        => 'warning',
                'icon'        => 'fa-copy',
            ];
        }

        // Colonnes communes
        $cols1  = $d1['columns'] ?? [];
        $cols2  = $d2['columns'] ?? [];
        $common = array_intersect($cols1, $cols2);

        if (!empty($common)) {
            $insights[] = [
                'title'       => 'Colonnes communes détectées',
                'description' => sprintf('%d colonne(s) en commun : %s. Ces colonnes peuvent être comparées directement.', count($common), implode(', ', array_slice($common, 0, 5))),
                'type'        => 'info',
                'icon'        => 'fa-link',
            ];
        }

        // Colonnes numériques et statistiques
        $numCols1 = array_filter($s1['columnStats'] ?? [], fn($c) => $c['type'] === 'numeric');
        if (!empty($numCols1)) {
            $best = array_key_first(array_slice($numCols1, 0, 1));
            $stat = $numCols1[$best];
            $insights[] = [
                'title'       => "Colonne « $best » analysée",
                'description' => sprintf(
                    'Min: %s | Max: %s | Moyenne: %s | Total: %s',
                    number_format($stat['min'] ?? 0, 2, ',', ' '),
                    number_format($stat['max'] ?? 0, 2, ',', ' '),
                    number_format($stat['avg'] ?? 0, 2, ',', ' '),
                    number_format($stat['sum'] ?? 0, 2, ',', ' ')
                ),
                'type'        => 'info',
                'icon'        => 'fa-chart-line',
            ];
        }

        return $insights;
    }

    // ── Anomalies ─────────────────────────────────────────────────────────────

    private function buildAnomalies(
        array $rows1, array $rows2,
        array $s1, array $s2,
        array $d1, array $d2
    ): array {
        $anomalies = [];

        // Doublons fichier 1
        if (($s1['duplicates'] ?? 0) > 0) {
            $anomalies[] = [
                'field'       => 'Lignes entières',
                'description' => sprintf('%d ligne(s) identique(s) détectée(s).', $s1['duplicates']),
                'severity'    => $s1['duplicates'] > 10 ? 'high' : 'medium',
                'file'        => 'file1 — ' . $d1['fileName'],
            ];
        }

        // Doublons fichier 2
        if (($s2['duplicates'] ?? 0) > 0) {
            $anomalies[] = [
                'field'       => 'Lignes entières',
                'description' => sprintf('%d ligne(s) identique(s) détectée(s).', $s2['duplicates']),
                'severity'    => $s2['duplicates'] > 10 ? 'high' : 'medium',
                'file'        => 'file2 — ' . $d2['fileName'],
            ];
        }

        // Colonnes avec taux de vide élevé (> 20%)
        foreach ($s1['columnStats'] ?? [] as $col => $stat) {
            $rate = ($s1['totalRows'] ?? 1) > 0
                ? ($stat['missing'] ?? 0) / ($s1['totalRows']) * 100
                : 0;
            if ($rate > 20) {
                $anomalies[] = [
                    'field'       => $col,
                    'description' => sprintf('%.1f%% de valeurs manquantes dans cette colonne.', $rate),
                    'severity'    => $rate > 50 ? 'high' : 'medium',
                    'file'        => 'file1 — ' . $d1['fileName'],
                ];
            }
        }

        foreach ($s2['columnStats'] ?? [] as $col => $stat) {
            $rate = ($s2['totalRows'] ?? 1) > 0
                ? ($stat['missing'] ?? 0) / ($s2['totalRows']) * 100
                : 0;
            if ($rate > 20) {
                $anomalies[] = [
                    'field'       => $col,
                    'description' => sprintf('%.1f%% de valeurs manquantes dans cette colonne.', $rate),
                    'severity'    => $rate > 50 ? 'high' : 'medium',
                    'file'        => 'file2 — ' . $d2['fileName'],
                ];
            }
        }

        // Valeurs aberrantes (> moyenne + 3*écart-type simulé)
        foreach ($s1['columnStats'] ?? [] as $col => $stat) {
            if (($stat['type'] ?? '') === 'numeric' && isset($stat['max'], $stat['avg'])) {
                if ($stat['avg'] > 0 && $stat['max'] > $stat['avg'] * 10) {
                    $anomalies[] = [
                        'field'       => $col,
                        'description' => sprintf(
                            'Valeur max (%.2f) très éloignée de la moyenne (%.2f). Possible outlier.',
                            $stat['max'], $stat['avg']
                        ),
                        'severity'    => 'low',
                        'file'        => 'file1 — ' . $d1['fileName'],
                    ];
                }
            }
        }

        return $anomalies;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function getRows(array $data): array
    {
        $sheet = $data['sheetNames'][0] ?? null;
        return $sheet ? ($data['sheets'][$sheet] ?? []) : [];
    }

    private function getCommonNumericCols(array $colStats1, array $colStats2): array
    {
        $num1 = array_keys(array_filter($colStats1, fn($c) => ($c['type'] ?? '') === 'numeric'));
        $num2 = array_keys(array_filter($colStats2, fn($c) => ($c['type'] ?? '') === 'numeric'));

        $common = array_intersect($num1, $num2);

        // Si pas de colonnes communes, prendre les colonnes numériques du fichier 1
        if (empty($common)) {
            $common = array_slice($num1, 0, 4);
        }

        return array_slice($common, 0, 5); // Max 5 colonnes
    }
}
