<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Serasa negativation of a debt. Internal legal record; changes only via LegalEscalationService. */
class SerasaRecord extends Model
{
    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_INCLUDED = 'included';

    public const STATUS_EXCLUDED = 'excluded';

    public const STATUS_SKIPPED = 'skipped';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_PENDING_REVIEW => 'Em análise',
        self::STATUS_APPROVED => 'Aprovada',
        self::STATUS_REJECTED => 'Rejeitada',
        self::STATUS_INCLUDED => 'Negativado',
        self::STATUS_EXCLUDED => 'Excluído',
        self::STATUS_SKIPPED => 'Não negativar',
    ];

    /** Statuses that block a new request for the same debt. */
    public const OPEN_STATUSES = [self::STATUS_PENDING_REVIEW, self::STATUS_APPROVED, self::STATUS_INCLUDED];

    protected $fillable = [
        'debt_id', 'status', 'analysis_notes', 'evidence_path', 'evidence_original_name', 'skip_justification',
        'requested_by', 'decided_by', 'decided_at', 'decision_notes', 'included_on', 'included_by',
        'excluded_on', 'exclusion_reason',
    ];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'included_on' => 'date', 'excluded_on' => 'date'];
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }
}
