<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only: how much of a transaction went to which installment.
 * A refund adds a negative row pointing at the row it reverses.
 */
class PaymentAllocation extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'payment_transaction_id', 'debt_id', 'agreement_installment_id', 'debt_installment_id',
        'reverses_allocation_id', 'amount_cents',
    ];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Alocações de pagamento são imutáveis.'));
        static::deleting(fn () => throw new LogicException('Alocações de pagamento não podem ser excluídas.'));
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class, 'payment_transaction_id');
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function agreementInstallment(): BelongsTo
    {
        return $this->belongsTo(AgreementInstallment::class);
    }

    public function debtInstallment(): BelongsTo
    {
        return $this->belongsTo(DebtInstallment::class);
    }
}
