<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Whether a recovered allocation is attributable to documented collection
 * work. Created as "pending" for every positive allocation; only a finance
 * reviewer moves it on (see AttributionService).
 */
class AttributionDecision extends Model
{
    use Auditable;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ATTRIBUTED = 'attributed';

    public const STATUS_NOT_ATTRIBUTED = 'not_attributed';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_PENDING => 'Aguardando análise',
        self::STATUS_ATTRIBUTED => 'Atribuído',
        self::STATUS_NOT_ATTRIBUTED => 'Não atribuído',
    ];

    protected $fillable = [
        'payment_allocation_id', 'debt_id', 'contract_version_id', 'status', 'eligible_cents',
        'reason', 'decided_by', 'decided_at',
    ];

    protected function casts(): array
    {
        return ['eligible_cents' => 'integer', 'decided_at' => 'datetime'];
    }

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(PaymentAllocation::class, 'payment_allocation_id');
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function contractVersion(): BelongsTo
    {
        return $this->belongsTo(ContractVersion::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Collection actions cited as evidence. */
    public function evidence(): BelongsToMany
    {
        return $this->belongsToMany(CollectionAction::class, 'attribution_evidence')->withPivot('created_at');
    }

    public function commissionEntries(): HasMany
    {
        return $this->hasMany(CommissionEntry::class);
    }
}
