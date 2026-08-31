<?php

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Calcule le chiffre d'affaire de l'usine.
 *
 * Pour chaque article de la table `edi` :
 *   Quantité totale = Σ (quantité de chaque semaine w202630, w202631, ...)
 *   Prix/pièce       = Amount trouvé dans `prix_par_piece` pour ce Material
 *   CA de l'article   = Quantité totale × Prix/pièce
 *
 * Chiffre d'affaire usine = Σ CA de tous les articles.
 *
 * Coût et marge (si la table `cout` est renseignée) :
 *   Coût/pièce  = costing_result (table `cout`, exprimé pour 1000 pièces) ÷ 1000
 *   Coût article = Quantité totale × Coût/pièce
 *   Marge article = CA article − Coût article
 *   Calculé uniquement pour les articles ayant à la fois un prix ET un coût
 *   sans ambiguïté (sinon exclus, comme pour le CA).
 */
class RevenueCalculatorService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function calculer(): array
    {
        $conn = $this->em->getConnection();

        // ── 1. Charge les prix, en détectant les articles à prix multiples ───
        // Un article avec plusieurs prix DIFFÉRENTS dans le fichier est considéré
        // comme une anomalie (pas de règle métier pour choisir) : il est mis à
        // part dans multiPriceMaterials et exclu du calcul du CA.
        $priceRows           = $conn->fetchAllAssociative('SELECT material, amount FROM prix_par_piece');
        $amountsByMaterial   = [];
        foreach ($priceRows as $r) {
            $mat = trim((string)$r['material']);
            $amt = round((float)$r['amount'], 2);
            if (!isset($amountsByMaterial[$mat])) {
                $amountsByMaterial[$mat] = [];
            }
            if (!in_array($amt, $amountsByMaterial[$mat], true)) {
                $amountsByMaterial[$mat][] = $amt;
            }
        }

        $priceByMaterial     = [];
        $multiPriceMaterials = [];
        foreach ($amountsByMaterial as $mat => $amounts) {
            if (count($amounts) === 1) {
                $priceByMaterial[$mat] = $amounts[0];
            } else {
                sort($amounts);
                $multiPriceMaterials[$mat] = $amounts;
            }
        }

        // ── 1bis. Charge les coûts (table `cout`), même logique anti-ambiguïté ──
        // costing_result est exprimé pour 1000 pièces → coût/pièce = valeur ÷ 1000.
        $costRows          = [];
        try {
            $costRows = $conn->fetchAllAssociative('SELECT material, costing_result FROM cout');
        } catch (\Throwable) {}

        $costsByMaterial = [];
        foreach ($costRows as $r) {
            $mat = trim((string)$r['material']);
            $cpp = round((float)$r['costing_result'] / 1000, 4);
            if (!isset($costsByMaterial[$mat])) {
                $costsByMaterial[$mat] = [];
            }
            if (!in_array($cpp, $costsByMaterial[$mat], true)) {
                $costsByMaterial[$mat][] = $cpp;
            }
        }

        $costByMaterial      = [];
        $multiCostMaterials  = [];
        foreach ($costsByMaterial as $mat => $amounts) {
            if (count($amounts) === 1) {
                $costByMaterial[$mat] = $amounts[0];
            } else {
                sort($amounts);
                $multiCostMaterials[$mat] = $amounts;
            }
        }

        // ── 2. Détecte les colonnes semaine de la table `edi` ────────────────
        $weekCols = $conn->fetchAllAssociative(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'edi'
             AND COLUMN_NAME REGEXP '^w[0-9]{6}$'
             ORDER BY COLUMN_NAME"
        );
        $weekCols = array_map(fn($c) => $c['COLUMN_NAME'], $weekCols);

        if (empty($weekCols)) {
            return [
                'lines' => [], 'linesNoPrice' => [], 'linesMultiPrice' => [], 'weekly' => [], 'byProject' => [],
                'grand_total_qty' => 0, 'grand_total_revenue' => 0.0, 'grand_total_cost' => 0.0, 'grand_total_profit' => 0.0,
                'nb_articles' => 0, 'nb_priced' => 0, 'nb_no_price' => 0, 'nb_multi_price' => 0, 'nb_projects' => 0,
                'nb_costed' => 0, 'nb_no_cost' => 0,
            ];
        }

        // ── 3. Charge chaque article avec sa quantité par semaine ────────────
        $ediRows = $conn->fetchAllAssociative('SELECT * FROM edi');

        // ── 4. Quantité × Prix, article par article + cumul par semaine ─────
        // 3 catégories mutuellement exclusives : prix clair (compté dans le CA),
        // sans prix, prix multiples/contradictoires (ni l'un ni l'autre).
        $lines             = [];
        $linesNoPrice      = [];
        $linesMultiPrice   = [];
        $grandTotalQty     = 0;
        $grandTotalRevenue = 0.0;
        $grandTotalCost    = 0.0;
        $grandTotalProfit  = 0.0;
        $nbCosted          = 0;
        $nbNoCost          = 0;
        $weeklyQty         = array_fill_keys($weekCols, 0);
        $weeklyRevenue     = array_fill_keys($weekCols, 0.0);
        $projectAgg        = [];

        foreach ($ediRows as $row) {
            $material = trim((string)($row['material'] ?? ''));
            if ($material === '') continue;

            $price        = $priceByMaterial[$material] ?? null;
            $costPerPiece = (!isset($multiCostMaterials[$material])) ? ($costByMaterial[$material] ?? null) : null;
            $totalQty     = 0;

            foreach ($weekCols as $wc) {
                $qty = (int)($row[$wc] ?? 0);
                $totalQty += $qty;
                $weeklyQty[$wc] += $qty;
                if ($price !== null) {
                    $weeklyRevenue[$wc] += $qty * $price;
                }
            }

            // ── Cumul par projet (colonne project_name de la table edi) ──────
            $project = trim((string)($row['project_name'] ?? ''));
            if ($project === '') $project = 'Non renseigné';
            if (!isset($projectAgg[$project])) {
                $projectAgg[$project] = [
                    'project' => $project, 'qty' => 0, 'revenue' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'nb_articles' => 0,
                ];
            }
            $projectAgg[$project]['qty']         += $totalQty;
            $projectAgg[$project]['nb_articles']++;
            $priceKnown = $price !== null && !isset($multiPriceMaterials[$material]);
            $costKnown  = $costPerPiece !== null;
            if ($priceKnown) {
                $projectAgg[$project]['revenue'] += $totalQty * $price;
            }
            if ($costKnown) {
                $projectAgg[$project]['cost'] += $totalQty * $costPerPiece;
            }
            if ($priceKnown && $costKnown) {
                $projectAgg[$project]['profit'] += $totalQty * ($price - $costPerPiece);
            }

            if (isset($multiPriceMaterials[$material])) {
                $linesMultiPrice[] = [
                    'material' => $material,
                    'qty'      => $totalQty,
                    'prices'   => $multiPriceMaterials[$material],
                ];
                continue;
            }

            if ($price === null) {
                $linesNoPrice[] = ['material' => $material, 'qty' => $totalQty];
                continue;
            }

            $revenue = $totalQty * $price;
            $cost    = $costKnown ? $totalQty * $costPerPiece : null;
            $profit  = $cost !== null ? $revenue - $cost : null;

            if ($cost !== null) { $nbCosted++; $grandTotalCost += $cost; $grandTotalProfit += $profit; }
            else                { $nbNoCost++; }

            $lines[] = [
                'material'       => $material,
                'qty'            => $totalQty,
                'price'          => $price,
                'revenue'        => round($revenue, 2),
                'cost_per_piece' => $costPerPiece,
                'cost'           => $cost !== null ? round($cost, 2) : null,
                'profit'         => $profit !== null ? round($profit, 2) : null,
            ];

            $grandTotalQty     += $totalQty;
            $grandTotalRevenue += $revenue;
        }

        usort($lines, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
        usort($linesNoPrice, fn($a, $b) => $b['qty'] <=> $a['qty']);
        usort($linesMultiPrice, fn($a, $b) => $b['qty'] <=> $a['qty']);

        $weekly = [];
        foreach ($weekCols as $wc) {
            $weekly[] = [
                'week'    => (int)substr($wc, 1),
                'qty'     => $weeklyQty[$wc],
                'revenue' => round($weeklyRevenue[$wc], 2),
            ];
        }

        $byProject = array_values($projectAgg);
        foreach ($byProject as &$p) {
            $p['revenue'] = round($p['revenue'], 2);
            $p['cost']    = round($p['cost'], 2);
            $p['profit']  = round($p['profit'], 2);
            $p['margin_pct'] = $p['revenue'] > 0 ? round($p['profit'] / $p['revenue'] * 100, 1) : 0.0;
        }
        unset($p);
        usort($byProject, fn($a, $b) => $b['revenue'] <=> $a['revenue']);

        $byProjectProfit = $byProject;
        usort($byProjectProfit, fn($a, $b) => $b['profit'] <=> $a['profit']);

        return [
            'lines'               => $lines,
            'linesNoPrice'        => $linesNoPrice,
            'linesMultiPrice'     => $linesMultiPrice,
            'weekly'              => $weekly,
            'byProject'           => $byProject,
            'byProjectProfit'     => $byProjectProfit,
            'grand_total_qty'     => $grandTotalQty,
            'grand_total_revenue' => round($grandTotalRevenue, 2),
            'grand_total_cost'    => round($grandTotalCost, 2),
            'grand_total_profit'  => round($grandTotalProfit, 2),
            'nb_articles'         => count($lines) + count($linesNoPrice) + count($linesMultiPrice),
            'nb_priced'           => count($lines),
            'nb_no_price'         => count($linesNoPrice),
            'nb_multi_price'      => count($linesMultiPrice),
            'nb_costed'           => $nbCosted,
            'nb_no_cost'          => $nbNoCost,
            'nb_projects'         => count($byProject),
        ];
    }
}
