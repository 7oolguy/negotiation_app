<?php

namespace App\Support;

use App\Models\Debt;

/** Display rules for a debt shared by web-app screens (labels, badge tone, holds). */
class DebtPresenter
{
    public static function statusLabel(string $status): string
    {
        return Debt::STATUSES[$status] ?? $status;
    }

    public static function statusTone(string $status): string
    {
        return match ($status) {
            Debt::STATUS_SETTLED => 'success',
            Debt::STATUS_WRITTEN_OFF => 'neutral',
            Debt::STATUS_AGREED, Debt::STATUS_NEGOTIATING => 'neutral',
            default => 'warning',
        };
    }

    /** "Cobrança pausada: contestada, ..." or null when no hold is active. */
    public static function holdLabel(Debt $debt): ?string
    {
        $holds = array_filter([
            $debt->is_disputed ? 'contestada' : null,
            $debt->is_suspended ? 'suspensa' : null,
            $debt->under_payment_verification ? 'pagamento em verificação' : null,
        ]);

        return $holds === [] ? null : 'Cobrança pausada: '.implode(', ', $holds);
    }
}
