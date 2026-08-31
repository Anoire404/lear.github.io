<?php

namespace App\Service;

use App\Repository\RoutingStepRepository;
use App\Repository\EdiLineRepository;
use App\Repository\EdiRawRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Calcule la matrice de charge et de capacité de l'usine par processus et par semaine.
 *
 * Sources de données :
 *   - Table `edi` (ou `edi_line` / `edi_weekly_quantity`) : demandes client (Article M × Semaine W = Quantité)
 *   - Table `routing` (ou `routing_step`)                 : PPH, processus (WorkCtr) et opérations par article
 *
 * Règle de calcul centrale :
 *   Pour chaque article M, semaine W et opération passant par le processus P :
 *     Heures(M, W, P) = Quantité(M, W) ÷ PPH(M, P)
 *
 *   Charge(P, W) = Σ_{M passant par P} [ Quantité(M, W) ÷ PPH(M, P) ]
 *
 *   Capacité(P)  = 112.5h × N_machines(P)
 *   Marge(P, W)  = Capacité(P) - Charge(P, W)
 *   Taux(P, W)   = (Charge(P, W) ÷ Capacité(P)) × 100%
 */
class CapacityCalculatorService
{
    public const HEURES_SHIFT        = 7.5;
    public const NB_SHIFTS           = 3;
    public const JOURS_SEMAINE       = 5;
    public const CAPACITE_PAR_MACHINE = self::HEURES_SHIFT * self::NB_SHIFTS * self::JOURS_SEMAINE; // 112.5h

    public const PROCESS_MAPPING = [
        'SHB-SW01' => 'LSW/SW ( Assembly SINUS Plant 01)',
        'SHB-FL01' => 'Flex (Plant 01)',
        'SHB-PSIN' => 'Punch (PAD SINUS Plant 01)',
        'SHB-KJ01' => 'KJ Station (Assembly SINUS Plant 01)',
        'SHB-LY01' => 'Layering SINUS (Plant 01)',
        'SHB-LSIN' => 'Line-up (PAD SINUS Plant 01)',
        'SHB-HA01' => 'Harness Assembly',
        'SHB-HCU1' => 'HITCU activity (Harness)',
        'SHB-CW01' => 'Cutting wire ( Harness)',
        'SHB-FA01' => 'FAWL Assembly S2C (Plant 01)',
        'SHB-SE01' => 'Sewing (Plant 01)',
        'SHB-LU01' => 'Line-UP ( PAD S2C Plant 01)',
        'SHB-P001' => 'Punch ( PAD S2C Plant 01)',
        'SHB-LA01' => 'Lamination (PAD SINUS Plant 01)',
        'SHB-HAIG' => 'Harness Assembly (IGB)',
        'SHB-CT01' => 'Tube cutting (Harness)',
        'SHB-CWIG' => 'Cutting wire (IGB)',
        'SHB-CTIG' => 'Tube cutting (IGB)',
        'SHB-NTC1' => 'NTC assembly (Harness)',
    ];

    public const SUMMARY_ORDER = [
        'SHB-SW01' => 1,
        'SHB-FL01' => 2,
        'SHB-PSIN' => 3,
        'SHB-KJ01' => 4,
        'SHB-LY01' => 5,
        'SHB-LSIN' => 6,
        'SHB-HA01' => 7,
        'SHB-HCU1' => 8,
        'SHB-CW01' => 9,
        'SHB-FA01' => 10,
        'SHB-SE01' => 11,
        'SHB-LU01' => 12,
        'SHB-P001' => 13,
        'SHB-LA01' => 14,
        'SHB-HAIG' => 15,
        'SHB-CT01' => 16,
        'SHB-CWIG' => 17,
        'SHB-CTIG' => 18,
        'SHB-NTC1' => 19,
    ];

    public function __construct(
        private readonly RoutingStepRepository  $routingRepo,
        private readonly EdiLineRepository      $ediRepo,
        private readonly EdiRawRepository       $ediRawRepo,
        private readonly EntityManagerInterface $em,
    ) {}

    public function calculer(): array
    {
        $conn = $this->em->getConnection();

        // ── 1. Récupération des informations de machines par WorkCtr ─────────
        $workCtrInfo = $this->loadWorkCtrInfo($conn);

        // ── 2. Chargement du catalogue complet ROUTING indexé par Material ──
        $routingByMaterial = $this->loadRoutingIndex($conn);

        // Table `structure` (Finished Good → SFG) : donne la vraie composition de
        // chaque article EDI, utilisée pour les 19 process (au lieu de deviner des
        // suffixes de code).
        $structureIndex = $this->loadStructureIndex($conn);

        // ── 3. Détection des semaines EDI ────────────────────────────────────
        $useRaw      = $this->ediRawRepo->countAll() > 0;
        $weekColumns = $useRaw ? $this->getEdiWeekColumns($conn) : [];
        $weeks       = [];

        if ($useRaw && !empty($weekColumns)) {
            $weeks = $weekColumns;
        } else {
            $weeks = $this->getEdiLineWeeks($conn);
        }

        // ── 4. Calcul de la charge : Heures = Σ Qty / PPH et Pièces par Process & Semaine ─
        $raw            = [];
        $noMatch        = [];
        $noMatchDetails = [];
        $totalArticles  = 0;

        if ($useRaw && !empty($weekColumns)) {
            // Lecture directe de la table pivot `edi`
            $ediRows = $conn->fetchAllAssociative("SELECT * FROM edi");
            $totalArticles = count($ediRows);

            foreach ($ediRows as $ediRow) {
                $material = trim((string)($ediRow['material'] ?? ''));
                if ($material === '') continue;

                $steps = $this->getAllStepsForFg($material, $structureIndex, $routingByMaterial);

                if (empty($steps)) {
                    $noMatch[$material] = true;
                    foreach ($weekColumns as $week) {
                        $qty = (int)($ediRow["w{$week}"] ?? 0);
                        if ($qty > 0) {
                            $noMatchDetails[] = [
                                'material' => $material,
                                'week'     => $week,
                                'quantity' => $qty,
                            ];
                        }
                    }
                    continue;
                }

                foreach ($weekColumns as $week) {
                    $qty = (int)($ediRow["w{$week}"] ?? 0);
                    if ($qty <= 0) continue;

                    // Suit les processus déjà touchés par cet article cette semaine pour le comptage pièces
                    $seenWcThisWeek = [];

                    foreach ($steps as $step) {
                        $wc = $this->resolveTargetWorkCtr($step);
                        if ($wc === null) continue;

                        $pph     = (float)$step['pph'];
                        $empStep = max(1, (int)($step['nb_employees'] ?? 1));
                        if ($pph <= 0) continue;

                        $hours = $qty / $pph;

                        if (!isset($raw[$wc][$week])) {
                            $raw[$wc][$week] = ['heures' => 0.0, 'pieces' => 0, 'employee_hours' => 0.0];
                        }
                        $raw[$wc][$week]['heures'] += $hours;
                        // Employés × heures pour cet article : un article qui a besoin de 2 ou 4
                        // opérateurs simultanés à ce poste pèse 2× ou 4× plus lourd dans le besoin
                        // en effectif de la semaine, pas seulement dans les heures machine.
                        $raw[$wc][$week]['employee_hours'] += $hours * $empStep;

                        if (!isset($seenWcThisWeek[$wc])) {
                            $raw[$wc][$week]['pieces'] += $qty;
                            $seenWcThisWeek[$wc] = true;
                        }
                    }
                }
            }
        } else {
            // Fallback via tables edi_line / edi_weekly_quantity
            $lines = $this->ediRepo->findAll();
            $totalArticles = count($lines);

            foreach ($lines as $line) {
                $material   = $line->getRootMaterial();
                $steps = $this->getAllStepsForFg($material, $structureIndex, $routingByMaterial);

                if (empty($steps)) {
                    $noMatch[$material] = true;
                    foreach ($line->getWeeklyQuantities() as $wq) {
                        if ($wq->getQuantity() > 0) {
                            $noMatchDetails[] = [
                                'material' => $material,
                                'week'     => $wq->getWeek(),
                                'quantity' => $wq->getQuantity(),
                            ];
                        }
                    }
                    continue;
                }

                foreach ($line->getWeeklyQuantities() as $wq) {
                    $week = $wq->getWeek();
                    $qty  = $wq->getQuantity();
                    if ($qty <= 0) continue;

                    if (!in_array($week, $weeks, true)) {
                        $weeks[] = $week;
                    }

                    $seenWcThisWeek = [];

                    foreach ($steps as $step) {
                        $wc = $this->resolveTargetWorkCtr($step);
                        if ($wc === null) continue;

                        $pph     = (float)$step['pph'];
                        $empStep = max(1, (int)($step['nb_employees'] ?? 1));
                        if ($pph <= 0) continue;

                        $hours = $qty / $pph;

                        if (!isset($raw[$wc][$week])) {
                            $raw[$wc][$week] = ['heures' => 0.0, 'pieces' => 0, 'employee_hours' => 0.0];
                        }
                        $raw[$wc][$week]['heures'] += $hours;
                        $raw[$wc][$week]['employee_hours'] += $hours * $empStep;

                        if (!isset($seenWcThisWeek[$wc])) {
                            $raw[$wc][$week]['pieces'] += $qty;
                            $seenWcThisWeek[$wc] = true;
                        }
                    }
                }
            }
            sort($weeks);
        }

        // ── 5. Complète les 19 processus usine avec toutes les semaines ───────
        foreach (self::PROCESS_MAPPING as $wc => $name) {
            if (!isset($raw[$wc])) {
                $raw[$wc] = [];
            }
            foreach ($weeks as $w) {
                if (!isset($raw[$wc][$w])) {
                    $raw[$wc][$w] = [
                        'heures'         => 0.0,
                        'pieces'         => 0,
                        'employee_hours' => 0.0,
                    ];
                }
            }
            ksort($raw[$wc]);
        }

        // ── 5bis. Ratio réel "employés par machine" par process, pondéré par la
        // charge réelle (Σ heures×employés ÷ Σ heures sur toutes les semaines EDI),
        // à la place de l'hypothèse fixe "1 opérateur/machine". Les articles les plus
        // produits pèsent plus lourd que ceux du catalogue jamais commandés.
        // Repli sur la moyenne simple du catalogue Routing (déjà dans workCtrInfo) si
        // le process n'a aucune demande EDI sur la période.
        foreach ($raw as $wc => $weeksData) {
            $sumHeures    = 0.0;
            $sumEmpHeures = 0.0;
            foreach ($weeksData as $weekData) {
                $sumHeures    += (float)($weekData['heures']         ?? 0);
                $sumEmpHeures += (float)($weekData['employee_hours'] ?? 0);
            }
            if ($sumHeures > 0) {
                $workCtrInfo[$wc]['nb_employees'] = $sumEmpHeures / $sumHeures;
            }
        }

        // ── 6. Construction de la matrice finale & calcul des marges/taux ───
        $final                  = [];
        $totalPlantHoursByWeek  = array_fill_keys($weeks, 0.0);
        $totalPlantPiecesByWeek = array_fill_keys($weeks, 0);
        $grandTotalHours        = 0.0;
        $grandTotalPieces       = 0;
        $processTotalHours      = [];
        $processTotalPieces     = [];

        foreach ($raw as $wc => $weeksData) {
            $info        = $workCtrInfo[$wc] ?? ['name' => $wc, 'nb' => 1];
            $nbMachines  = max(1, (int)$info['nb']);
            $displayName = self::PROCESS_MAPPING[$wc] ?? ((string)$info['name']);
            $capacite    = round(self::CAPACITE_PAR_MACHINE * $nbMachines, 1);

            $procHoursSum  = 0.0;
            $procPiecesSum = 0;

            foreach ($weeksData as $week => $data) {
                $h           = round((float)($data['heures']       ?? 0), 2);
                $pieces      = (int)($data['pieces']               ?? 0);
                // nb_employees TOTAL = nb_employees_par_machine × nb_machines × 3 (3×8h shifts, usine 24h/24)
                // nb_employees_par_machine vient du ratio réel pondéré par la charge EDI (étape 5bis),
                // pas d'une hypothèse fixe à 1 ; on arrondit seulement le résultat final pour ne pas
                // perdre la précision du ratio (ex: 4.67 emp/machine, pas 4).
                $empPerMachine = (float)($workCtrInfo[$wc]['nb_employees'] ?? 1);
                $nbEmployees   = (int)round($empPerMachine * $nbMachines * self::NB_SHIFTS);
                $marge         = round($capacite - $h, 2);
                $taux        = $capacite > 0 ? round($h / $capacite * 100, 1) : 0;
                $statut      = $h <= $capacite ? 'OK' : 'DEPASSEMENT';

                // Besoin réel en employés de la semaine : Σ (heures de chaque article × nb
                // d'employés que CET article demande à ce poste) ÷ 37.5h (=1 employé sur 1
                // shift × 5 jours). Contrairement à $nbEmployees ci-dessus (effectif théorique
                // fixe, 1 opérateur/machine), ce chiffre tient compte des articles qui ont
                // besoin de 2 ou 4 opérateurs simultanés (ex: certains articles Line-UP).
                $employeeHours       = (float)($data['employee_hours'] ?? 0);
                $nbEmployeesNeeded   = (int)ceil($employeeHours / (self::HEURES_SHIFT * self::JOURS_SEMAINE));

                $final[$displayName][$week] = [
                    'heures'                => $h,
                    'pieces'                => $pieces,
                    'nb_employees'          => $nbEmployees,
                    'nb_employees_needed'   => $nbEmployeesNeeded,
                    'emp_per_machine'       => round($empPerMachine, 2),
                    'nb_machines'           => $nbMachines,
                    'capacite'              => $capacite,
                    'marge'                => $marge,
                    'taux'                 => $taux,
                    'statut'               => $statut,
                    'work_ctr'             => $wc,
                ];

                $procHoursSum  += $h;
                $procPiecesSum += $pieces;

                if (isset($totalPlantHoursByWeek[$week])) {
                    $totalPlantHoursByWeek[$week]  += $h;
                    $totalPlantPiecesByWeek[$week] += $pieces;
                }
            }

            $processTotalHours[$displayName]  = round($procHoursSum, 1);
            $processTotalPieces[$displayName] = $procPiecesSum;
            $grandTotalHours  += $procHoursSum;
            $grandTotalPieces += $procPiecesSum;

            ksort($final[$displayName]);
        }

        // ── 7. Tri selon l'ordre Summary_ Hall 1 (les 19 processus) ─────────
        $summaryOrder = self::SUMMARY_ORDER;

        uasort($final, function ($a, $b) use ($summaryOrder) {
            $wcA = $a[array_key_first($a)]['work_ctr'] ?? '';
            $wcB = $b[array_key_first($b)]['work_ctr'] ?? '';
            $oA  = $summaryOrder[$wcA] ?? 999;
            $oB  = $summaryOrder[$wcB] ?? 999;
            return $oA !== $oB ? $oA - $oB : strcmp($wcA, $wcB);
        });

        // ── 8. Statistiques et faits marquants ───────────────────────────────
        $mostLoadedProc = null;
        $maxProcH       = 0;
        foreach ($processTotalHours as $procName => $h) {
            if ($h > $maxProcH) {
                $maxProcH       = $h;
                $mostLoadedProc = $procName;
            }
        }

        $mostLoadedWeek = null;
        $maxWeekH       = 0;
        foreach ($totalPlantHoursByWeek as $w => $h) {
            if ($h > $maxWeekH) {
                $maxWeekH       = $h;
                $mostLoadedWeek = $w;
            }
        }

        return [
            'data'             => $final,
            'weeks'            => $weeks,
            'no_match'         => array_keys($noMatch),
            'no_match_details' => $noMatchDetails,
            'plant_totals'     => [
                'by_week'              => array_map(fn($h) => round($h, 1), $totalPlantHoursByWeek),
                'pieces_by_week'       => $totalPlantPiecesByWeek,
                'grand_total_hours'    => round($grandTotalHours, 1),
                'grand_total_pieces'   => $grandTotalPieces,
                'total_articles'       => $totalArticles,
                'process_total_hours'  => $processTotalHours,
                'process_total_pieces' => $processTotalPieces,
                'most_loaded_process'  => $mostLoadedProc ?? '—',
                'most_loaded_week'     => $mostLoadedWeek !== null ? 'S' . $mostLoadedWeek : '—',
            ],
        ];
    }

    /**
     * Retrouve toutes les lignes routing concernant un article EDI (Finished Good),
     * pour les 19 process :
     *   1. Sur le code du Finished Good lui-même.
     *   2. Sur chacun de ses semi-finis (SFG) réels, retrouvés via la table
     *      `structure` (finished_good → sfg) — la vraie composition de l'article,
     *      quel que soit le code du SFG (ex: "HA863018/S05VB" pour FG "1000863018/S11").
     *   3. Repli par heuristique de suffixes devinés (getRoutingStepsForEdiMaterial)
     *      uniquement si le FG est absent de la table `structure`.
     */
    private function getAllStepsForFg(string $material, array $structureIndex, array $routingByMaterial): array
    {
        if (!isset($structureIndex[$material])) {
            return $this->getRoutingStepsForEdiMaterial($material, $routingByMaterial);
        }

        $steps    = [];
        $addedIds = [];

        $addFrom = function (string $mat) use (&$steps, &$addedIds, $routingByMaterial) {
            foreach ($routingByMaterial[$mat] ?? [] as $step) {
                $id = $step['id'] ?? ($mat . '_' . ($step['op_ac'] ?? ''));
                if (isset($addedIds[$id])) continue;
                $addedIds[$id] = true;
                $steps[] = $step;
            }
        };

        $addFrom($material);
        foreach ($structureIndex[$material] as $sfg) {
            $addFrom($sfg);
        }

        return $steps;
    }

    /**
     * Détermine à quel process (clé WorkCtr canonique) rattacher une étape de routing.
     */
    private function resolveTargetWorkCtr(array $step): ?string
    {
        $wc = $step['work_ctr'];
        return isset(self::PROCESS_MAPPING[$wc]) ? $wc : null;
    }

    /**
     * Charge le mapping Finished Good → [SFG...] depuis la table `structure`.
     * Sert à retrouver les vraies pièces semi-finies d'un article EDI.
     */
    private function loadStructureIndex($conn): array
    {
        $index = [];
        try {
            $rows = $conn->fetchAllAssociative(
                "SELECT finished_good, sfg FROM structure WHERE finished_good != '' AND sfg != ''"
            );
            foreach ($rows as $r) {
                $fg  = trim($r['finished_good']);
                $sfg = trim($r['sfg']);
                $index[$fg][] = $sfg;
                $fgUpper = strtoupper($fg);
                if ($fgUpper !== $fg) {
                    $index[$fgUpper][] = $sfg;
                }
            }
        } catch (\Throwable) {}
        return $index;
    }

    /**
     * Fait correspondre un article EDI à toutes ses étapes de production (Routing).
     *
     * Règle d'appariement :
     *   1. Correspondance exacte (insensible à la casse) : "L003718790NCPAc" → "L003718790NCPAC"
     *   2. Sous-ensembles avec suffixes lettre / multi-lettres : "05723-01" → "05723-01X", "05723-01XX", "05723-01Q"
     *   3. Variantes de référence partageant des sous-ensembles : "1000413728/S14B" → "1000413728/S14B" + "1000413728/S14Q" + "1000413728/S14X"
     *   4. Préfixe général : tout matériau ROUTING commençant par le code EDI (base identique).
     */
    public function getRoutingStepsForEdiMaterial(string $ediMat, array $routingByMaterial): array
    {
        $steps    = [];
        $addedIds = [];

        $addSteps = function (array $matchedSteps) use (&$steps, &$addedIds) {
            foreach ($matchedSteps as $s) {
                $id = $s['id'] ?? ($s['material'] . '_' . ($s['op_ac'] ?? '') . '_' . ($s['work_ctr'] ?? '') . '_' . ($s['pph'] ?? ''));
                if (!isset($addedIds[$id])) {
                    $addedIds[$id] = true;
                    $steps[] = $s;
                }
            }
        };

        $ediTrim  = trim($ediMat);
        $ediUpper = strtoupper($ediTrim);

        // 1. Correspondance exacte (sensible et insensible à la casse)
        if (isset($routingByMaterial[$ediTrim])) {
            $addSteps($routingByMaterial[$ediTrim]);
        }
        if (isset($routingByMaterial[$ediUpper])) {
            $addSteps($routingByMaterial[$ediUpper]);
        }

        // 2. Sous-ensembles avec suffixes fréquents (1 ou 2 lettres)
        $suffixes = ['X', 'Q', 'W', 'Y', 'Z', 'A', 'B', 'C', 'D', 'E', 'F', 'XX', 'QQ', 'WW', 'YY', 'ZZ', '-A', '-B', '-X', '-Q'];
        foreach (array_unique([$ediTrim, $ediUpper]) as $baseMat) {
            foreach ($suffixes as $suf) {
                $subKey = $baseMat . $suf;
                if (isset($routingByMaterial[$subKey])) {
                    $addSteps($routingByMaterial[$subKey]);
                }
            }
        }

        // 3. Cas des variantes terminant par des lettres après /S\d+ (ex: /S14B, /S21AT)
        if (preg_match('/^(.*\/S\d+)[A-Za-z]*$/i', $ediTrim, $m)) {
            $root = strtoupper($m[1]);
            foreach (['', 'Q', 'X', 'W', 'Y', 'Z', 'A', 'B', 'C', 'D', 'XX', 'QQ'] as $suf) {
                $subKey = $root . $suf;
                if (isset($routingByMaterial[$subKey])) {
                    $addSteps($routingByMaterial[$subKey]);
                }
            }
        }

        // 4. Recherche par préfixe sur la table de routage si aucun step trouvé ou pour capturer les sous-ensembles
        if (empty($steps)) {
            $ediPrefix = $ediUpper;
            foreach ($routingByMaterial as $rMat => $rSteps) {
                if (str_starts_with(strtoupper(trim($rMat)), $ediPrefix)) {
                    $addSteps($rSteps);
                }
            }
        }

        return $steps;
    }

    /**
     * Charge l'index complet du ROUTING depuis la table routing (ou routing_step).
     */
    private function loadRoutingIndex($conn): array
    {
        $routingByMaterial = [];

        try {
            $rows = $conn->fetchAllAssociative("
                SELECT id, material, op_ac, operation_text, pph, nb_employees, short_text, work_ctr
                FROM routing
                WHERE pph > 0 AND work_ctr IS NOT NULL AND work_ctr != ''
            ");

            if (!empty($rows)) {
                foreach ($rows as $r) {
                    $mat = trim($r['material']);
                    $matUpper = strtoupper($mat);
                    $routingByMaterial[$mat][] = $r;
                    if ($matUpper !== $mat) {
                        $routingByMaterial[$matUpper][] = $r;
                    }
                }
                return $routingByMaterial;
            }
        } catch (\Throwable) {}

        // Fallback vers table routing_step
        try {
            $steps = $this->routingRepo->findAll();
            foreach ($steps as $s) {
                if ($s->getPph() > 0 && $s->getWorkCtr()) {
                    $mat = trim($s->getMaterialCode());
                    $matUpper = strtoupper($mat);
                    $row = [
                        'id'             => $s->getId(),
                        'material'       => $mat,
                        'op_ac'          => $s->getOpAc(),
                        'operation_text' => $s->getOperationText(),
                        'pph'            => $s->getPph(),
                        'short_text'     => $s->getShortText(),
                        'work_ctr'       => $s->getWorkCtr(),
                    ];
                    $routingByMaterial[$mat][] = $row;
                    if ($matUpper !== $mat) {
                        $routingByMaterial[$matUpper][] = $row;
                    }
                }
            }
        } catch (\Throwable) {}

        return $routingByMaterial;
    }

    /**
     * Charge le mapping WorkCtr → {name, nb_machines, nb_employees}.
     * nb_employees = moyenne simple (non pondérée) du nb d'employés/opération du
     * catalogue Routing pour ce WorkCtr — sert de repli quand le process n'a aucune
     * demande EDI sur la période (calculer() la remplace sinon par la moyenne
     * pondérée par la charge réelle, à l'étape 5bis).
     */
    private function loadWorkCtrInfo($conn): array
    {
        $workCtrInfo = [];

        try {
            $steps = $this->routingRepo->findAll();
            $sumEmpByWc   = [];
            $countByWc    = [];
            foreach ($steps as $step) {
                $wc = $step->getWorkCtr() ?: 'Unknown';
                if (!isset($workCtrInfo[$wc])) {
                    $workCtrInfo[$wc] = [];
                }
                $workCtrInfo[$wc]['name'] = self::PROCESS_MAPPING[$wc] ?? ($step->getShortText() ?: $wc);
                $workCtrInfo[$wc]['nb']   = $step->getNbMachines();
                $sumEmpByWc[$wc] = ($sumEmpByWc[$wc] ?? 0) + $step->getNbEmployees();
                $countByWc[$wc]  = ($countByWc[$wc]  ?? 0) + 1;
            }
            foreach ($sumEmpByWc as $wc => $sum) {
                $workCtrInfo[$wc]['nb_employees'] = $sum / $countByWc[$wc];
            }
        } catch (\Throwable) {}

        // Assure que tous les 19 processus ont une entrée
        foreach (self::PROCESS_MAPPING as $wc => $name) {
            if (!isset($workCtrInfo[$wc])) {
                $workCtrInfo[$wc] = ['name' => $name, 'nb' => 1, 'nb_employees' => 1];
            } else {
                $workCtrInfo[$wc]['name'] = $name;
                if (!isset($workCtrInfo[$wc]['nb_employees'])) {
                    $workCtrInfo[$wc]['nb_employees'] = 1;
                }
            }
        }

        return $workCtrInfo;
    }

    /**
     * Récupère les semaines depuis les colonnes de la table `edi` (w202630, etc.).
     */
    private function getEdiWeekColumns($conn): array
    {
        try {
            $columns = $conn->fetchAllAssociative(
                "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'edi'
                 AND COLUMN_NAME REGEXP '^w[0-9]{6}$'
                 ORDER BY COLUMN_NAME"
            );
            return array_map(
                fn($c) => (int)substr($c['COLUMN_NAME'], 1),
                $columns
            );
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Récupère les semaines depuis edi_weekly_quantity.
     */
    private function getEdiLineWeeks($conn): array
    {
        try {
            $rows = $conn->fetchAllAssociative("SELECT DISTINCT week FROM edi_weekly_quantity ORDER BY week");
            return array_map(fn($r) => (int)$r['week'], $rows);
        } catch (\Throwable) {
            return [];
        }
    }
}
