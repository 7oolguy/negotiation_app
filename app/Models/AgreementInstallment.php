<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Scheduled payment of an agreement. installment_number 0 is the entry.
 * paid_cents/status are written only by Phase 7 payment reconciliation.
 */
class AgreementInstallment extends Model
{
    use Auditable, HasFactory;

    public const STATUS_OPEN = 'open';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_OPEN => 'Em aberto',
        self::STATUS_PARTIAL => 'Parcial',
        self::STATUS_PAID => 'Paga',
        self::STATUS_CANCELLED => 'Cancelada',
    ];

    protected $fillable = [
        'agreement_id',
        'installment_number',
        'due_date',
        'amount_cents',
        'paid_cents',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'installment_number' => 'integer',
            'due_date' => 'date',
            'amount_cents' => 'integer',
            'paid_cents' => 'integer',
        ];
    }

    public function agreement(): BelongsTo
    {
        return $this->belongsTo(Agreement::class);
    }

    public function totalCents(): int
    {
        return $this->amount_cents;
    }

    public function remainingCents(): int
    {
        return max(0, $this->amount_cents - $this->paid_cents);
    }

    public function isEntry(): bool
    {
        return $this->installment_number === 0;
    }
}
