<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** A closed month of a school's prestação de contas. Immutable once written. */
class Statement extends Model
{
    use Auditable;

    protected $fillable = [
        'school_id', 'period_start', 'received_cents', 'negotiated_cents', 'fee_cents', 'expenses_cents',
        'total_due_cents', 'lines', 'closed_by', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date', 'closed_at' => 'datetime', 'lines' => 'array',
            'received_cents' => 'integer', 'negotiated_cents' => 'integer', 'fee_cents' => 'integer',
            'expenses_cents' => 'integer', 'total_due_cents' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Prestação de contas fechada não pode ser alterada.'));
        static::deleting(fn () => throw new LogicException('Prestação de contas fechada não pode ser excluída.'));
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}
