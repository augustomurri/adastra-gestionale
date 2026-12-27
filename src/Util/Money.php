<?php

namespace App\Util;

/** Aritmetica decimale su stringhe (bcmath), con arrotondamento commerciale. */
final class Money
{
    public static function round(string $value, int $scale = 2): string
    {
        $half = '0.'.str_repeat('0', $scale).'5';

        return bccomp($value, '0', 10) >= 0
            ? bcadd($value, $half, $scale)
            : bcsub($value, $half, $scale);
    }

    /** Legge un numero scritto all'italiana o all'inglese ("1.234,50", "1234.5"). */
    public static function parse(mixed $input, int $scale = 2, string $default = '0'): string
    {
        $s = preg_replace('/[^\d,.\-]/', '', (string) $input);
        if ($s === '' || $s === null) {
            return self::round($default, $scale);
        }
        if (str_contains($s, ',')) {
            $s = str_replace(['.', ','], ['', '.'], $s);
        }
        if (!is_numeric($s)) {
            return self::round($default, $scale);
        }

        return self::round($s, $scale);
    }

    public static function add(string ...$values): string
    {
        $sum = '0';
        foreach ($values as $v) {
            $sum = bcadd($sum, $v, 2);
        }

        return $sum;
    }

    /** Toglie gli zeri finali inutili: "2.500" → "2,5", "3.000" → "3". */
    public static function trim(string $value): string
    {
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return str_replace('.', ',', $value);
    }
}
