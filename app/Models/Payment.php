<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A payment made by the guardian, recorded by hand (staff or school) or by
 * import. Proof alone is not confirmation: it counts as money only after the
 * finance team confirms it. Rules live in PaymentService.
 */
class Payment extends Model
{
    use Auditable;

    public const STATUS_REPORTED = 'reported';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUSES = [
        self::STATUS_REPORTED => 'Aguardando conferência',
        self::STATUS_CONFIRMED => 'Confirmado',
        self::STATUS_REJECTED => 'Recusado',
        self::STATUS_REFUNDED => 'Estornado',
    ];

    /*
     * How the guardian paid. The money is always the school's (the office
     * never holds it); a direct payment at the school may or may not earn a
     * fee, depending on the contract (fee_on_direct_payments).
     */
    public const VIA_COLLECTION = 'collection';

    public const VIA_SCHOOL = 'school';

    public const CHANNELS = [
        self::VIA_COLLECTION => 'Pela cobrança',
        self::VIA_SCHOOL => 'Direto na escola',
    ];

    public const METHODS = ['pix' => 'Pix', 'boleto' => 'Boleto', 'transferencia' => 'Transferência', 'dinheiro' => 'Dinheiro', 'cartao' => 'Cartão', 'outro' => 'Outro'];

    protected $fillable = [
        'debt_id', 'amount_cents', 'paid_on', 'method', 'paid_via', 'case_stage', 'status', 'unallocated_cents',
        'evidence_path', 'evidence_original_name', 'notes', 'reported_by',
        'reviewed_by', 'reviewed_at', 'review_notes', 'refunded_by', 'refunded_at', 'refund_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'unallocated_cents' => 'integer',
            'paid_on' => 'date',
            'reviewed_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function statusTone(): string
    {
        return match ($this->status) {
            self::STATUS_CONFIRMED => 'success',
            self::STATUS_REJECTED, self::STATUS_REFUNDED => 'danger',
            default => 'warning',
        };
    }
}
