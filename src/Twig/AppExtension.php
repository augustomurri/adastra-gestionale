<?php

namespace App\Twig;

use App\Util\Money;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

class AppExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('money', fn ($v, int $decimals = 2) => number_format((float) $v, $decimals, ',', '.').' €'),
            new TwigFilter('price', function ($v) {
                // Fino a 4 decimali, ma almeno 2: "12,50", "0,085"
                $s = number_format((float) $v, 4, ',', '.');

                return preg_replace('/0{1,2}$/', '', $s).' €';
            }),
            new TwigFilter('qty', fn ($v) => Money::trim((string) $v)),
            new TwigFilter('dmy', fn (?\DateTimeInterface $d) => $d ? $d->format('d/m/Y') : '—'),
        ];
    }
}
