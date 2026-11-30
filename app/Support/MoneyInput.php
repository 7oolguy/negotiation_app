<?php

namespace App\Support;

/** Parses money typed by people ("1.234,56", "1234,5", "1234.56") into integer cents, without floats. */
class MoneyInput
{
    public static function toCents(?string $value): ?int
    {
        $value = str_replace([' ', 'R$'], '', trim((string) $value));

        // pt-BR: "." groups thousands, "," is the decimal separator.
        if (str_contains($value, ',')) {
            $value = str_replace(['.', ','], ['', '.'], $value);
        }

        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }
}
