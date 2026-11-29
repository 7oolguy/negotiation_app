<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Payment the school says it received outside BomTrato. Proof alone is not
 * confirmation: only a finance verification turns it into a transaction.
 */
class ExternalPaymentReport extends Model
{
    use Auditable;

    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'debt_id', 'reported_by', 'reported_amount_cents', 'paid_on', 'payment_method', 'evidence_path',
        'evidence_original_name', 'status', 'verified_amount_cents', 'reviewed_by', 'reviewed_at', 'review_notes',
    ];

    protected function casts(): array
    {
        return [
            'reported_amount_cents' => 'integer',
            'verified_amount_cents' => 'integer',
            'paid_on' => 'date',
            'reviewed_at' => 'datetime',
        ];
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function transaction(): HasOne
    {
        return $this->hasOne(PaymentTransaction::class);
    }
}
