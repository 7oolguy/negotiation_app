<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Deadline, hearing, expense or docket movement of a judicial case. */
class JudicialCaseEvent extends Model
{
    public const TYPE_DEADLINE = 'deadline';

    public const TYPE_HEARING = 'hearing';

    public const TYPE_EXPENSE = 'expense';

    public const TYPE_MOVEMENT = 'movement';

    /** @var array<string, string> */
    public const TYPES = [
        self::TYPE_DEADLINE => 'Prazo',
        self::TYPE_HEARING => 'Audiência',
        self::TYPE_EXPENSE => 'Despesa',
        self::TYPE_MOVEMENT => 'Andamento',
    ];

    /** Types that sit on the calendar and must be marked done. */
    public const SCHEDULED_TYPES = [self::TYPE_DEADLINE, self::TYPE_HEARING];

    protected $fillable = ['judicial_case_id', 'type', 'title', 'occurs_at', 'amount_cents', 'notes', 'completed_at', 'created_by'];

    protected function casts(): array
    {
        return ['occurs_at' => 'datetime', 'completed_at' => 'datetime', 'amount_cents' => 'integer'];
    }

    public function judicialCase(): BelongsTo
    {
        return $this->belongsTo(JudicialCase::class);
    }

    /** Pending deadlines/hearings up to $until (overdue ones included). */
    public function scopePendingUntil(Builder $query, \DateTimeInterface $until): Builder
    {
        return $query->whereIn('type', self::SCHEDULED_TYPES)->whereNull('completed_at')->where('occurs_at', '<=', $until);
    }
}
