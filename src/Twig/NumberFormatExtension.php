<?php

namespace App\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Formate les nombres selon la langue active : "1 234,56" en FR, "1,234.56" en EN.
 */
class NumberFormatExtension extends AbstractExtension
{
    public function __construct(private readonly RequestStack $requestStack) {}

    public function getFilters(): array
    {
        return [
            new TwigFilter('lnum', $this->formatNumber(...)),
        ];
    }

    public function formatNumber(mixed $value, int $decimals = 0): string
    {
        $locale = $this->requestStack->getCurrentRequest()?->getLocale() ?? 'fr';
        [$decPoint, $thousandsSep] = $locale === 'en' ? ['.', ','] : [',', ' '];

        return number_format((float) $value, $decimals, $decPoint, $thousandsSep);
    }
}
