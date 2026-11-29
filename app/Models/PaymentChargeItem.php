<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One debt (optionally one agreement installment) covered by a charge. */
class PaymentChargeItem extends Model
{
    protected $fillable = ['payment_charge_id', 'debt_id', 'agreement_installment_id', 'position', 'amount_cents'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'amount_cents' => 'integer'];
    }

    public function charge(): BelongsTo
    {
        return $this->belongsTo(PaymentCharge::class, 'payment_charge_id');
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function agreementInstallment(): BelongsTo
    {
        return $this->belongsTo(AgreementInstallment::class);
    }
}
