<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A confirmed money movement. Payments and refunds are separate rows;
 * amount_cents is always positive and `type` gives the direction.
 */
class PaymentTransaction extends Model
{
    use Auditable;

    public const SOURCE_PLATFORM = 'platform';

    public const SOURCE_EXTERNAL = 'external';

    public const TYPE_PAYMENT = 'payment';

    public const TYPE_REFUND = 'refund';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_SETTLED = 'settled';

    protected $fillable = [
        'payment_charge_id', 'external_payment_report_id', 'parent_transaction_id', 'source', 'type', 'provider',
        'provider_transaction_id', 'amount_cents', 'fee_cents', 'unallocated_cents', 'status', 'paid_at', 'settled_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'fee_cents' => 'integer',
            'unallocated_cents' => 'integer',
            'paid_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function charge(): BelongsTo
    {
        return $this->belongsTo(PaymentCharge::class, 'payment_charge_id');
    }

    public function externalReport(): BelongsTo
    {
        return $this->belongsTo(ExternalPaymentReport::class, 'external_payment_report_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_transaction_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(self::class, 'parent_transaction_id')->where('type', self::TYPE_REFUND);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function refundedCents(): int
    {
        return (int) $this->refunds()->sum('amount_cents');
    }
}
