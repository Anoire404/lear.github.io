<?php

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Assistant en langage naturel simple, à base de mots-clés (pas d'IA/LLM externe —
 * l'app est locale et hors-ligne). Pour chaque question, on cherche l'intention la
 * plus probable parmi une liste fixe, on calcule la réponse à partir des services
 * de calcul existants, et on propose éventuellement une action de navigation.
 *
 * Bilingue FR/EN : les mots-clés déclencheurs couvrent les deux langues, et les
 * réponses passent par le traducteur Symfony (répond dans la langue de l'interface
 * courante, indépendamment de la langue de la question posée).
 *
 * Ajouter une intention = ajouter une entrée dans matchIntent() + sa méthode
 * handleXxx() correspondante, + les clés chat.reply.* dans les deux fichiers de
 * traduction. Chaque intention est indépendante des autres.
 */
class ChatbotService
{
    /**
     * Phrases-clés pour reconnaître un process cité en langage naturel, de la plus
     * spécifique à la plus générique (utilisé pour désambiguïser ex: "Punch SINUS"
     * vs "Punch S2C"). Le score de correspondance = longueur de la phrase trouvée.
     */
    private const PROCESS_KEYWORDS = [
        'SHB-FA01' => ['fawl assembly s2c', 'fawl assembly', 'fawl'],
        'SHB-SE01' => ['sewing'],
        'SHB-SW01' => ['lsw/sw', 'lsw sw', 'sw assembly sinus'],
        'SHB-PSIN' => ['punch pad sinus', 'punch sinus'],
        'SHB-P001' => ['punch pad s2c', 'punch s2c'],
        'SHB-KJ01' => ['kj station', 'kj'],
        'SHB-LY01' => ['layering sinus', 'layering'],
        'SHB-LSIN' => ['line-up pad sinus', 'line up pad sinus', 'lineup sinus', 'line-up sinus'],
        'SHB-LU01' => ['line-up pad s2c', 'line up pad s2c', 'lineup s2c', 'line-up s2c', 'line-up', 'line up', 'lineup'],
        'SHB-HAIG' => ['harness assembly igb', 'harness igb'],
        'SHB-HA01' => ['harness assembly', 'harness'],
        'SHB-HCU1' => ['hitcu'],
        'SHB-CWIG' => ['cutting wire igb'],
        'SHB-CW01' => ['cutting wire harness', 'cutting wire'],
        'SHB-CTIG' => ['tube cutting igb'],
        'SHB-CT01' => ['tube cutting harness', 'tube cutting'],
        'SHB-NTC1' => ['ntc assembly', 'ntc'],
        'SHB-LA01' => ['lamination'],
        'SHB-FL01' => ['flex'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CapacityCalculatorService $capacityCalculator,
        private readonly RevenueCalculatorService $revenueCalculator,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * @return array{reply: string, action: array{type: string, url: string}|null}
     */
    public function ask(string $question): array
    {
        $q = $this->normalize($question);

        if ($q === '') {
            return $this->reply('chat.reply.no_question');
        }

        $intent = $this->matchIntent($q);

        return match ($intent) {
            'process_articles'     => $this->handleProcessArticles($q),
            'overloaded_processes' => $this->handleOverloadedProcesses(),
            'hall1_stats'          => $this->handleHall1Stats(),
            'total_revenue'        => $this->handleTotalRevenue(),
            'total_pieces'         => $this->handleTotalPieces(),
            'help'                 => $this->handleHelp(),
            default                => $this->handleUnknown(),
        };
    }

    private function normalize(string $s): string
    {
        $s = mb_strtolower(trim($s));
        // Retire les accents pour matcher plus large ("depasse" == "dépasse").
        $s = strtr($s, [
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'à' => 'a', 'â' => 'a', 'ô' => 'o', 'î' => 'i',
            'ï' => 'i', 'ù' => 'u', 'û' => 'u', 'ç' => 'c',
        ]);
        return $s;
    }

    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $n) {
            if (str_contains($haystack, $n)) return true;
        }
        return false;
    }

    private function matchIntent(string $q): string
    {
        $hasProcess = $this->containsAny($q, ['process', 'processus']);
        // FR "passe/dépasse la capacité" et EN "over/exceed capacity" sont des
        // façons courantes de dire "en surcharge" — combinées à "capacite"
        // pour éviter les faux positifs sur "passe"/"over" seuls.
        $hasOverload = $this->containsAny($q, ['depass', 'surcharge', 'overload', 'exceed'])
            || (str_contains($q, 'capacit') && $this->containsAny($q, ['passe', 'max', 'over']));

        // "quels articles passent par le process X" — prioritaire sur "surcharge"
        // car "passent" seul ne doit pas déclencher overloaded_processes ici.
        if ($this->containsAny($q, ['article']) && $this->resolveProcessWorkCtr($q) !== null) {
            return 'process_articles';
        }

        if ($hasProcess && $hasOverload) {
            return 'overloaded_processes';
        }

        $hasHall1 = $this->containsAny($q, ['hall1', 'hall 1', 'hall un', 'hall one']);
        $hasStats = $this->containsAny($q, ['stat', 'charge', 'courbe', 'graphique', 'chart', 'graph', 'load']);
        if ($hasHall1 && $hasStats) {
            return 'hall1_stats';
        }

        if ($this->containsAny($q, [
            "chiffre d'affaire", 'chiffre affaire', 'ca total',
            'revenue', 'combien on gagne', 'combien de ca', 'how much', 'turnover',
        ])) {
            return 'total_revenue';
        }

        if ($this->containsAny($q, [
            'combien de piece', 'nombre de piece', 'total piece', 'volume total',
            'how many piece', 'pieces total', 'total volume',
        ])) {
            return 'total_pieces';
        }

        if ($this->containsAny($q, ['aide', 'help', 'que peux-tu faire', 'quoi faire', 'what can you'])) {
            return 'help';
        }

        return 'unknown';
    }

    /**
     * Retrouve le WorkCtr (ex: SHB-FA01) le plus probablement cité dans la question,
     * en comparant les phrases-clés de PROCESS_KEYWORDS à la question normalisée.
     * Score = longueur de la phrase la plus longue trouvée (favorise les mentions
     * précises, ex: "punch pad s2c", sur les génériques, ex: "punch" seul).
     */
    private function resolveProcessWorkCtr(string $q): ?string
    {
        $best      = null;
        $bestScore = 0;
        foreach (self::PROCESS_KEYWORDS as $wc => $phrases) {
            foreach ($phrases as $phrase) {
                if (strlen($phrase) > $bestScore && str_contains($q, $phrase)) {
                    $bestScore = strlen($phrase);
                    $best      = $wc;
                }
            }
        }
        return $best;
    }

    private function handleProcessArticles(string $q): array
    {
        $wc = $this->resolveProcessWorkCtr($q);
        if ($wc === null) {
            return $this->reply('chat.reply.process_not_found');
        }

        $conn = $this->em->getConnection();
        try {
            $routingCount = (int)$conn->fetchOne('SELECT COUNT(*) FROM routing_step');
        } catch (\Throwable) {
            $routingCount = 0;
        }

        if ($routingCount === 0) {
            return $this->reply('chat.reply.capacity_not_imported', url: '/capacity/import');
        }

        $rows = $conn->fetchAllAssociative(
            'SELECT material_code, nb_employees FROM routing_step WHERE work_ctr = ? ORDER BY nb_employees DESC, material_code',
            [$wc]
        );

        $processName = CapacityCalculatorService::PROCESS_MAPPING[$wc] ?? $wc;

        if (empty($rows)) {
            return $this->reply('chat.reply.process_no_articles', ['%process%' => $processName]);
        }

        $totalEmployees = array_sum(array_map(fn($r) => (int)$r['nb_employees'], $rows));

        $sample = array_slice($rows, 0, 15);
        $lines  = array_map(
            fn($r) => sprintf('• %s — %d %s', $r['material_code'], $r['nb_employees'], $this->translator->trans('chat.reply.employees_word')),
            $sample
        );

        $intro = $this->translator->trans('chat.reply.process_articles_intro', [
            '%process%' => $processName,
            '%count%'   => count($rows),
            '%total%'   => $totalEmployees,
        ]);

        $reply = $intro . "\n" . implode("\n", $lines);
        if (count($rows) > count($sample)) {
            $reply .= "\n" . $this->translator->trans('chat.reply.process_articles_more', [
                '%more%' => count($rows) - count($sample),
            ]);
        }

        return $this->reply(null, url: '/capacity', rawText: $reply);
    }

    private function handleOverloadedProcesses(): array
    {
        $conn = $this->em->getConnection();
        try {
            $routingCount = (int)$conn->fetchOne('SELECT COUNT(*) FROM routing_step');
            $ediCount     = (int)$conn->fetchOne('SELECT COUNT(*) FROM edi');
        } catch (\Throwable) {
            $routingCount = $ediCount = 0;
        }

        if ($routingCount === 0 || $ediCount === 0) {
            return $this->reply('chat.reply.capacity_not_imported', url: '/capacity/import');
        }

        $result = $this->capacityCalculator->calculer();

        $overloaded = [];
        foreach ($result['data'] as $processName => $weeksData) {
            $maxTaux = 0;
            foreach ($weeksData as $week) {
                if (($week['statut'] ?? 'OK') !== 'OK') {
                    $maxTaux = max($maxTaux, (float)($week['taux'] ?? 0));
                }
            }
            if ($maxTaux > 0) {
                $overloaded[$processName] = $maxTaux;
            }
        }

        if (empty($overloaded)) {
            return $this->reply('chat.reply.no_overload', url: '/capacity');
        }

        arsort($overloaded);
        $lines = [];
        foreach ($overloaded as $name => $taux) {
            $lines[] = "• {$name} (max " . round($taux, 1) . "%)";
        }

        $intro = $this->translator->trans('chat.reply.overloaded_count', ['%count%' => count($overloaded)]);
        $reply = $intro . "\n" . implode("\n", $lines);

        return $this->reply(null, url: '/capacity', rawText: $reply);
    }

    private function handleHall1Stats(): array
    {
        return $this->reply('chat.reply.hall1_stats', url: '/capacity#hall1');
    }

    private function handleTotalRevenue(): array
    {
        $conn = $this->em->getConnection();
        try {
            $priceCount = (int)$conn->fetchOne('SELECT COUNT(*) FROM prix_par_piece');
            $ediCount   = (int)$conn->fetchOne('SELECT COUNT(*) FROM edi');
        } catch (\Throwable) {
            $priceCount = $ediCount = 0;
        }

        if ($priceCount === 0 || $ediCount === 0) {
            return $this->reply('chat.reply.revenue_not_imported', url: '/revenue/import');
        }

        $result = $this->revenueCalculator->calculer();
        $ca     = number_format($result['grand_total_revenue'], 0, ',', ' ');

        $reply = $this->translator->trans('chat.reply.total_revenue', [
            '%ca%'       => $ca,
            '%projects%' => $result['nb_projects'],
        ]);

        if ($result['nb_costed'] > 0) {
            $profit = number_format($result['grand_total_profit'], 0, ',', ' ');
            $reply .= ' ' . $this->translator->trans('chat.reply.total_margin', ['%profit%' => $profit]);
        }

        return $this->reply(null, url: '/revenue', rawText: $reply);
    }

    private function handleTotalPieces(): array
    {
        $conn = $this->em->getConnection();
        try {
            $routingCount = (int)$conn->fetchOne('SELECT COUNT(*) FROM routing_step');
            $ediCount     = (int)$conn->fetchOne('SELECT COUNT(*) FROM edi');
        } catch (\Throwable) {
            $routingCount = $ediCount = 0;
        }

        if ($routingCount === 0 || $ediCount === 0) {
            return $this->reply('chat.reply.capacity_not_imported', url: '/capacity/import');
        }

        $result = $this->capacityCalculator->calculer();
        $pieces = number_format($result['plant_totals']['grand_total_pieces'] ?? 0, 0, ',', ' ');
        $hours  = number_format($result['plant_totals']['grand_total_hours'] ?? 0, 1, ',', ' ');

        return $this->reply('chat.reply.total_pieces', [
            '%pieces%' => $pieces,
            '%hours%'  => $hours,
        ], '/capacity');
    }

    private function handleHelp(): array
    {
        $intro = $this->translator->trans('chat.reply.help_intro');
        $examples = [
            $this->translator->trans('chat.reply.help_ex1'),
            $this->translator->trans('chat.reply.help_ex2'),
            $this->translator->trans('chat.reply.help_ex3'),
            $this->translator->trans('chat.reply.help_ex4'),
            $this->translator->trans('chat.reply.help_ex5'),
        ];
        $reply = $intro . "\n" . implode("\n", array_map(fn($e) => "• {$e}", $examples));

        return $this->reply(null, rawText: $reply);
    }

    private function handleUnknown(): array
    {
        return $this->reply('chat.reply.unknown');
    }

    /**
     * $key : clé de traduction (utilisée avec $params) — laisser null pour fournir
     * directement du texte déjà composé via $rawText (listes, phrases concaténées).
     */
    private function reply(?string $key, ?array $params = null, ?string $url = null, ?string $rawText = null): array
    {
        $text = $rawText ?? $this->translator->trans($key, $params ?? []);

        return [
            'reply'  => $text,
            'action' => $url !== null ? ['type' => 'navigate', 'url' => $url] : null,
        ];
    }
}
