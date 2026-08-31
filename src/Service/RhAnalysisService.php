<?php

namespace App\Service;

/**
 * RhAnalysisService - Analyse RH dédiée
 * Colonnes attendues : Nom, Age, Salaire (variantes acceptées)
 * Calcule : KPIs, graphiques, tableau employés, projection salariale
 */
class RhAnalysisService
{
    // Noms de colonnes acceptés (insensible à la casse)
    private const COL_NOM     = ['nom', 'name', 'prénom', 'prenom', 'employee', 'employé',
                                  'full name', 'fullname', 'nom complet', 'libelle'];
    private const COL_PRENOM  = ['prenom', 'prénom', 'firstname', 'first name', 'forename'];
    private const COL_AGE     = ['age', 'âge', 'years', 'ans', 'year'];
    private const COL_SALAIRE = ['salaire', 'salary', 'sal', 'rémunération', 'remuneration',
                                  'wage', 'pay', 'salaire_base', 'salbase', 'montant',
                                  'salaire brut', 'salairebrut', 'brut'];

    /**
     * Point d'entrée : analyse les données et retourne la structure du dashboard
     */
    public function analyze(array $fileData): array
    {
        $rows = $this->getRows($fileData);

        if (empty($rows)) {
            throw new \RuntimeException('Le fichier Excel est vide ou illisible.');
        }

        $map = $this->detectColumns(array_keys($rows[0]));

        if (!$map['salaire'] || !$map['age']) {
            $available = implode(', ', array_map(
                fn($c) => '"' . $c . '"',
                array_keys($rows[0])
            ));
            throw new \RuntimeException(
                'Impossible de détecter automatiquement les colonnes Age et Salaire. ' .
                'Colonnes trouvées dans votre fichier : ' . $available . '. ' .
                'Renommez vos colonnes en "Age" et "Salaire" (ou "Salary", "Age", "Âge").'
            );
        }

        $employees = $this->extractEmployees($rows, $map);

        if (empty($employees)) {
            throw new \RuntimeException('Aucune donnée valide trouvée dans le fichier.');
        }

        return [
            'summary'   => $this->buildSummary($employees, $fileData['fileName']),
            'kpis'      => $this->buildKpis($employees),
            'charts'    => $this->buildCharts($employees),
            'employees' => $employees,
            'insights'  => $this->buildInsights($employees),
            'anomalies' => $this->buildAnomalies($employees),
            'columnMap' => $map,
        ];
    }

    /** Expose la détection de colonnes publiquement (pour le contrôleur) */
    public function detectColumnsPublic(array $headers): array
    {
        return $this->detectColumns($headers);
    }
    /** Analyse avec un mapping de colonnes fourni manuellement */
    public function analyzeWithMap(array $fileData, array $map): array
    {
        $rows = $this->getRows($fileData);

        if (empty($rows)) {
            throw new \RuntimeException('Le fichier Excel est vide ou illisible.');
        }

        $employees = $this->extractEmployees($rows, $map);

        if (empty($employees)) {
            throw new \RuntimeException(
                'Aucune donnée valide trouvée avec les colonnes sélectionnées. ' .
                'Vérifiez que les colonnes Age et Salaire contiennent des valeurs numériques.'
            );
        }

        return [
            'summary'   => $this->buildSummary($employees, $fileData['fileName']),
            'kpis'      => $this->buildKpis($employees),
            'charts'    => $this->buildCharts($employees),
            'employees' => $employees,
            'insights'  => $this->buildInsights($employees),
            'anomalies' => $this->buildAnomalies($employees),
            'columnMap' => $map,
        ];
    }

    private function detectColumns(array $headers): array
    {
        $map = ['nom' => null, 'prenom' => null, 'age' => null, 'salaire' => null];

        foreach ($headers as $header) {
            $lower = mb_strtolower(trim((string)$header));
            $norm  = str_replace([' ', '_', '-', '.'], '', $lower);

            // NOM
            if (!$map['nom']) {
                foreach (self::COL_NOM as $k) {
                    $kn = str_replace([' ','_'], '', $k);
                    if ($norm === $kn || $norm === $kn) { $map['nom'] = $header; break; }
                }
            }
            // PRÉNOM
            if (!$map['prenom']) {
                foreach (self::COL_PRENOM as $k) {
                    $kn = str_replace([' ','_'], '', $k);
                    if ($norm === $kn) { $map['prenom'] = $header; break; }
                }
            }
            // AGE
            if (!$map['age']) {
                foreach (self::COL_AGE as $k) {
                    if ($norm === $k || str_contains($norm, $k)) { $map['age'] = $header; break; }
                }
            }
            // SALAIRE
            if (!$map['salaire']) {
                foreach (self::COL_SALAIRE as $k) {
                    $kn = str_replace([' ','_'], '', $k);
                    if ($norm === $kn || str_contains($norm, $kn)) { $map['salaire'] = $header; break; }
                }
            }
        }

        return $map;
    }

    private function extractEmployees(array $rows, array $map): array
    {
        $employees = [];

        foreach ($rows as $i => $row) {
            $age     = isset($map['age'])     ? $row[$map['age']]     ?? null : null;
            $salaire = isset($map['salaire']) ? $row[$map['salaire']] ?? null : null;

            // Construire le nom complet : Nom + Prenom si les deux existent
            $nomVal    = isset($map['nom'])    && $map['nom']    ? trim((string)($row[$map['nom']]    ?? '')) : '';
            $prenomVal = isset($map['prenom']) && $map['prenom'] ? trim((string)($row[$map['prenom']] ?? '')) : '';

            if ($nomVal && $prenomVal) {
                $nom = $prenomVal . ' ' . $nomVal;
            } elseif ($nomVal) {
                $nom = $nomVal;
            } elseif ($prenomVal) {
                $nom = $prenomVal;
            } else {
                $nom = 'Employé ' . ($i + 1);
            }

            $age     = $this->toFloat($age);
            $salaire = $this->toFloat($salaire);

            if ($age === null || $salaire === null) continue;
            if ($age <= 0 || $salaire <= 0) continue;

            $employees[] = [
                'index'               => $i + 1,
                'nom'                 => $nom,
                'age'                 => (int)$age,
                'salaire'             => round($salaire, 2),
                'tranche_age'         => $this->getTrancheAge((int)$age),
                'salaire_futur_5ans'  => $this->projeterSalaire($salaire, (int)$age, 5),
                'salaire_futur_10ans' => $this->projeterSalaire($salaire, (int)$age, 10),
            ];
        }

        usort($employees, fn($a, $b) => $b['salaire'] <=> $a['salaire']);

        return $employees;
    }

    // ── Projection salariale ──────────────────────────────────────────────────
    // Modèle simple : taux d'augmentation annuel selon l'âge
    private function projeterSalaire(float $salaire, int $age, int $annees): float
    {
        // Taux annuel selon la tranche d'âge
        $taux = match(true) {
            $age < 30 => 0.045, // +4.5%/an (début carrière)
            $age < 40 => 0.035, // +3.5%/an (milieu carrière)
            $age < 50 => 0.025, // +2.5%/an (senior)
            default   => 0.015, // +1.5%/an (fin carrière)
        };

        return round($salaire * pow(1 + $taux, $annees), 2);
    }

    private function getTrancheAge(int $age): string
    {
        return match(true) {
            $age < 25 => '< 25 ans',
            $age < 35 => '25-34 ans',
            $age < 45 => '35-44 ans',
            $age < 55 => '45-54 ans',
            default   => '55+ ans',
        };
    }

    // ── Résumé ────────────────────────────────────────────────────────────────

    private function buildSummary(array $employees, string $fileName): string
    {
        $nb       = count($employees);
        $salaires = array_column($employees, 'salaire');
        $ages     = array_column($employees, 'age');
        $masseSal = array_sum($salaires);
        $ageMoy   = round(array_sum($ages) / $nb, 1);

        return sprintf(
            'Analyse RH de "%s" — %d employé(s), âge moyen %.1f ans, ' .
            'salaire moyen %s DA, masse salariale totale %s DA.',
            $fileName, $nb, $ageMoy,
            number_format(array_sum($salaires) / $nb, 2, ',', ' '),
            number_format($masseSal, 2, ',', ' ')
        );
    }

    // ── KPIs ──────────────────────────────────────────────────────────────────

    private function buildKpis(array $employees): array
    {
        $nb       = count($employees);
        $salaires = array_column($employees, 'salaire');
        $ages     = array_column($employees, 'age');

        $salMoy   = round(array_sum($salaires) / $nb, 2);
        $ageMoy   = round(array_sum($ages) / $nb, 1);
        $masseSal = round(array_sum($salaires), 2);
        $salMax   = max($salaires);
        $salMin   = min($salaires);

        // Projection masse salariale dans 5 ans
        $masseFuture5 = round(array_sum(array_column($employees, 'salaire_futur_5ans')), 2);
        $augMasse     = $masseSal > 0 ? round(($masseFuture5 - $masseSal) / $masseSal * 100, 1) : 0;

        return [
            [
                'label'      => 'Nombre d\'employés',
                'value'      => $nb,
                'unit'       => 'employés',
                'icon'       => 'fa-users',
                'color'      => '#D0021B',
                'trend'      => 'stable',
                'trendValue' => '',
            ],
            [
                'label'      => 'Âge moyen',
                'value'      => number_format($ageMoy, 1, ',', ''),
                'unit'       => 'ans',
                'icon'       => 'fa-cake-candles',
                'color'      => '#424242',
                'trend'      => 'stable',
                'trendValue' => '',
            ],
            [
                'label'      => 'Salaire moyen',
                'value'      => number_format($salMoy, 0, ',', ' '),
                'unit'       => 'DA',
                'icon'       => 'fa-money-bill-wave',
                'color'      => '#D0021B',
                'trend'      => 'up',
                'trendValue' => '',
            ],
            [
                'label'      => 'Masse salariale',
                'value'      => number_format($masseSal, 0, ',', ' '),
                'unit'       => 'DA / mois',
                'icon'       => 'fa-sack-dollar',
                'color'      => '#424242',
                'trend'      => 'up',
                'trendValue' => '',
            ],
            [
                'label'      => 'Salaire maximum',
                'value'      => number_format($salMax, 0, ',', ' '),
                'unit'       => 'DA',
                'icon'       => 'fa-arrow-trend-up',
                'color'      => '#2E7D32',
                'trend'      => 'up',
                'trendValue' => '',
            ],
            [
                'label'      => 'Salaire minimum',
                'value'      => number_format($salMin, 0, ',', ' '),
                'unit'       => 'DA',
                'icon'       => 'fa-arrow-trend-down',
                'color'      => '#E65100',
                'trend'      => 'down',
                'trendValue' => '',
            ],
            [
                'label'      => 'Masse salariale (5 ans)',
                'value'      => number_format($masseFuture5, 0, ',', ' '),
                'unit'       => 'DA — projection',
                'icon'       => 'fa-chart-line',
                'color'      => '#6C3FA0',
                'trend'      => 'up',
                'trendValue' => '+' . $augMasse . '%',
            ],
        ];
    }

    // ── Graphiques ────────────────────────────────────────────────────────────

    private function buildCharts(array $employees): array
    {
        $charts = [];
        $noms   = array_column($employees, 'nom');

        // ── 1. Salaires actuels (Bar horizontal) ─────────────────────────────
        $charts[] = [
            'id'          => 'chart_salaires',
            'type'        => 'horizontalBar',
            'title'       => 'Salaires des employés',
            'description' => 'Salaire actuel par employé (trié par ordre décroissant)',
            'labels'      => array_slice($noms, 0, 20),
            'datasets'    => [[
                'label'           => 'Salaire (DA)',
                'data'            => array_slice(array_column($employees, 'salaire'), 0, 20),
                'backgroundColor' => '#D0021B',
                'borderColor'     => '#A50116',
            ]],
        ];

        // ── 2. Comparaison Salaire actuel vs Projection 5 ans (Bar groupé) ───
        $top10     = array_slice($employees, 0, 10);
        $nomsTop   = array_column($top10, 'nom');
        $charts[]  = [
            'id'          => 'chart_projection',
            'type'        => 'bar',
            'title'       => 'Projection salariale à 5 ans',
            'description' => 'Comparaison salaire actuel vs estimation dans 5 ans (Top 10)',
            'labels'      => $nomsTop,
            'datasets'    => [
                [
                    'label'           => 'Salaire actuel (DA)',
                    'data'            => array_column($top10, 'salaire'),
                    'backgroundColor' => '#D0021B',
                    'borderColor'     => '#A50116',
                ],
                [
                    'label'           => 'Projection 5 ans (DA)',
                    'data'            => array_column($top10, 'salaire_futur_5ans'),
                    'backgroundColor' => '#757575',
                    'borderColor'     => '#424242',
                ],
            ],
        ];

        // ── 3. Répartition par tranche d'âge (Pie) ───────────────────────────
        $tranches = array_count_values(array_column($employees, 'tranche_age'));
        ksort($tranches);
        $charts[] = [
            'id'          => 'chart_tranches_age',
            'type'        => 'pie',
            'title'       => 'Répartition par tranche d\'âge',
            'description' => 'Distribution des employés selon leur âge',
            'labels'      => array_keys($tranches),
            'datasets'    => [[
                'label'           => 'Employés',
                'data'            => array_values($tranches),
                'backgroundColor' => ['#D0021B','#424242','#757575','#9E9E9E','#BDBDBD'],
                'borderColor'     => '#fff',
            ]],
        ];

        // ── 4. Âge vs Salaire (Scatter simulé avec Line) ─────────────────────
        $byAge = [];
        foreach ($employees as $emp) {
            $byAge[$emp['age']][] = $emp['salaire'];
        }
        ksort($byAge);
        $ageLabels = array_keys($byAge);
        $ageMeans  = array_map(
            fn($sals) => round(array_sum($sals) / count($sals), 0),
            $byAge
        );
        $charts[] = [
            'id'          => 'chart_age_salaire',
            'type'        => 'line',
            'title'       => 'Relation Âge / Salaire moyen',
            'description' => 'Évolution du salaire moyen selon l\'âge',
            'labels'      => array_map(fn($a) => $a . ' ans', $ageLabels),
            'datasets'    => [[
                'label'           => 'Salaire moyen (DA)',
                'data'            => array_values($ageMeans),
                'backgroundColor' => 'rgba(208,2,27,0.15)',
                'borderColor'     => '#D0021B',
                'fill'            => true,
            ]],
        ];

        // ── 5. Projection 10 ans masse salariale (Doughnut) ──────────────────
        $massActuelle = round(array_sum(array_column($employees, 'salaire')), 0);
        $massFuture5  = round(array_sum(array_column($employees, 'salaire_futur_5ans')), 0);
        $massFuture10 = round(array_sum(array_column($employees, 'salaire_futur_10ans')), 0);
        $charts[] = [
            'id'          => 'chart_masse_projection',
            'type'        => 'doughnut',
            'title'       => 'Projection de la masse salariale',
            'description' => 'Évolution estimée sur 10 ans',
            'labels'      => ['Actuelle', 'Dans 5 ans', 'Dans 10 ans'],
            'datasets'    => [[
                'label'           => 'Masse salariale (DA)',
                'data'            => [$massActuelle, $massFuture5, $massFuture10],
                'backgroundColor' => ['#D0021B', '#757575', '#BDBDBD'],
                'borderColor'     => '#fff',
            ]],
        ];

        return $charts;
    }

    // ── Insights ──────────────────────────────────────────────────────────────

    private function buildInsights(array $employees): array
    {
        $insights = [];
        $nb       = count($employees);
        $salaires = array_column($employees, 'salaire');
        $ages     = array_column($employees, 'age');
        $salMoy   = array_sum($salaires) / $nb;
        $ageMoy   = array_sum($ages) / $nb;

        // Écart salarial
        $ecart = max($salaires) - min($salaires);
        $insights[] = [
            'title'       => 'Écart salarial',
            'description' => sprintf(
                'L\'écart entre le salaire le plus haut et le plus bas est de %s DA.',
                number_format($ecart, 0, ',', ' ')
            ),
            'type'        => $ecart > $salMoy * 2 ? 'warning' : 'info',
            'icon'        => 'fa-arrows-left-right',
        ];

        // Jeunesse de l'équipe
        if ($ageMoy < 35) {
            $insights[] = [
                'title'       => 'Équipe jeune',
                'description' => sprintf('Âge moyen de %.1f ans. Potentiel d\'évolution important.', $ageMoy),
                'type'        => 'success',
                'icon'        => 'fa-star',
            ];
        } elseif ($ageMoy > 50) {
            $insights[] = [
                'title'       => 'Équipe expérimentée',
                'description' => sprintf('Âge moyen de %.1f ans. Planifier les départs à la retraite.', $ageMoy),
                'type'        => 'warning',
                'icon'        => 'fa-triangle-exclamation',
            ];
        }

        // Employés sous le salaire moyen
        $sousMoyenne = count(array_filter($salaires, fn($s) => $s < $salMoy));
        $pct = round($sousMoyenne / $nb * 100);
        $insights[] = [
            'title'       => 'Employés sous la moyenne',
            'description' => sprintf(
                '%d employé(s) (%d%%) ont un salaire inférieur à la moyenne (%s DA).',
                $sousMoyenne, $pct, number_format($salMoy, 0, ',', ' ')
            ),
            'type'        => $pct > 60 ? 'warning' : 'info',
            'icon'        => 'fa-user-minus',
        ];

        // Coût de projection
        $massActuelle = array_sum($salaires);
        $massFuture5  = array_sum(array_column($employees, 'salaire_futur_5ans'));
        $augmentation = round(($massFuture5 - $massActuelle) / $massActuelle * 100, 1);
        $insights[] = [
            'title'       => 'Coût salarial futur',
            'description' => sprintf(
                'La masse salariale augmentera de +%s%% dans 5 ans, passant à %s DA.',
                $augmentation, number_format($massFuture5, 0, ',', ' ')
            ),
            'type'        => 'info',
            'icon'        => 'fa-chart-line',
        ];

        return $insights;
    }

    // ── Anomalies ─────────────────────────────────────────────────────────────

    private function buildAnomalies(array $employees): array
    {
        $anomalies = [];
        $salaires  = array_column($employees, 'salaire');
        $ages      = array_column($employees, 'age');
        $salMoy    = array_sum($salaires) / count($salaires);

        // Salaires très élevés (> 3x la moyenne)
        foreach ($employees as $emp) {
            if ($emp['salaire'] > $salMoy * 3) {
                $anomalies[] = [
                    'field'       => $emp['nom'],
                    'description' => sprintf(
                        'Salaire de %s DA — 3x supérieur à la moyenne (%s DA).',
                        number_format($emp['salaire'], 0, ',', ' '),
                        number_format($salMoy, 0, ',', ' ')
                    ),
                    'severity'    => 'medium',
                    'file'        => 'Vérification recommandée',
                ];
            }
        }

        // Salaires très bas (< 30% de la moyenne)
        foreach ($employees as $emp) {
            if ($emp['salaire'] < $salMoy * 0.3) {
                $anomalies[] = [
                    'field'       => $emp['nom'],
                    'description' => sprintf(
                        'Salaire de %s DA — très inférieur à la moyenne (%s DA).',
                        number_format($emp['salaire'], 0, ',', ' '),
                        number_format($salMoy, 0, ',', ' ')
                    ),
                    'severity'    => 'high',
                    'file'        => 'Action requise',
                ];
            }
        }

        // Âges hors plage normale
        foreach ($employees as $emp) {
            if ($emp['age'] < 18 || $emp['age'] > 70) {
                $anomalies[] = [
                    'field'       => $emp['nom'],
                    'description' => sprintf('Âge de %d ans — hors plage normale (18-70).', $emp['age']),
                    'severity'    => 'high',
                    'file'        => 'Vérifier les données',
                ];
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

    private function toFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') return null;
        // Supprimer espaces, virgules comme séparateurs de milliers, symboles monétaires
        $clean = preg_replace('/[^\d.,\-]/', '', str_replace(' ', '', (string)$value));
        $clean = str_replace(',', '.', $clean);
        return is_numeric($clean) ? (float)$clean : null;
    }
}
