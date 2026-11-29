<?php

namespace App\Support;

/** BRL / percentage formatting for integer centavos and basis points. */
final class Money
{
    public static function brl(?int $cents): string
    {
        return $cents === null ? '—' : 'R$ '.number_format($cents / 100, 2, ',', '.');
    }

    public static function bps(?int $bps): string
    {
        return $bps === null ? '—' : number_format($bps / 100, 2, ',', '.').'%';
    }
}
