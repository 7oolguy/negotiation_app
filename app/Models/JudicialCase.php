<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Judicial track of a debt. The review (should we file?) is a separate
 * stage from the filing itself: nothing is "in court" until it is filed.
 */
class JudicialCase extends Model
{
    public const STAGE_REVIEW = 'judicial_review';

    public const STAGE_FILING_APPROVED = 'filing_approved';

    public const STAGE_NOT_FILED = 'not_filed';

    public const STAGE_FILED = 'filed';

    public const STAGE_CLOSED = 'closed';

    /** @var array<string, string> */
    public const STAGES = [
        self::STAGE_REVIEW => 'Análise judicial',
        self::STAGE_FILING_APPROVED => 'Ajuizamento aprovado',
        self::STAGE_NOT_FILED => 'Não ajuizar',
        self::STAGE_FILED => 'Ajuizado',
        self::STAGE_CLOSED => 'Encerrado',
    ];

    public const OPEN_STAGES = [self::STAGE_REVIEW, self::STAGE_FILING_APPROVED, self::STAGE_FILED];

    protected $fillable = [
        'debt_id', 'stage', 'review_notes', 'requested_by', 'reviewed_by', 'reviewed_at', 'review_decision_notes',
        'lawyer_name', 'lawyer_oab', 'court', 'case_number', 'filed_on', 'closed_on', 'outcome', 'closure_notes',
    ];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'filed_on' => 'date', 'closed_on' => 'date'];
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(JudicialCaseEvent::class);
    }

    /** Sum of recorded case expenses, in cents. */
    public function expensesCents(): int
    {
        return (int) $this->events()->where('type', JudicialCaseEvent::TYPE_EXPENSE)->sum('amount_cents');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('stage', self::OPEN_STAGES);
    }
}
