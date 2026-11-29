<?php

namespace App\Models;

use App\Services\AttributionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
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
        // Every recovered centavo waits for a manual attribution decision (Phase 8, manual review first);
        // a refund reverses the matching share of any commission already earned.
        static::created(function (self $allocation): void {
            if ($allocation->reverses_allocation_id !== null) {
                app(AttributionService::class)->handleReversal($allocation);

                return;
            }

            if ($allocation->amount_cents > 0 && $allocation->reverses_allocation_id === null) {
                AttributionDecision::create([
                    'payment_allocation_id' => $allocation->getKey(),
                    'debt_id' => $allocation->debt_id,
                    'status' => AttributionDecision::STATUS_PENDING,
                ]);
            }
        });

        static::updating(fn () => throw new LogicException('Alocações de pagamento são imutáveis.'));
        static::deleting(fn () => throw new LogicException('Alocações de pagamento não podem ser excluídas.'));
    }

    public function attributionDecision(): HasOne
    {
        return $this->hasOne(AttributionDecision::class);
    }

    /** Cents of this allocation already reversed by refunds (positive number). */
    public function reversedCents(): int
    {
        return -1 * (int) self::where('reverses_allocation_id', $this->getKey())->sum('amount_cents');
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
