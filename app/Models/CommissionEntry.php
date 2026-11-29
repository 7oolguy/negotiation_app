<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** Append-only commission ledger row. Corrections are new negative rows. */
class CommissionEntry extends Model
{
    public const UPDATED_AT = null;

    public const TYPE_COMMISSION = 'commission';

    public const TYPE_REVERSAL = 'reversal';

    protected $fillable = [
        'school_id', 'debt_id', 'attribution_decision_id', 'contract_version_id', 'reverses_entry_id',
        'type', 'base_cents', 'rate_bps', 'amount_cents', 'reason', 'created_by',
    ];

    protected function casts(): array
    {
        return ['base_cents' => 'integer', 'rate_bps' => 'integer', 'amount_cents' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Lançamentos de comissão são imutáveis.'));
        static::deleting(fn () => throw new LogicException('Lançamentos de comissão não podem ser excluídos.'));
    }

    public function decision(): BelongsTo
    {
        return $this->belongsTo(AttributionDecision::class, 'attribution_decision_id');
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reverses_entry_id');
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(CommissionDispute::class);
    }

    public function invoiceLine(): HasOne
    {
        return $this->hasOne(CommissionInvoiceLine::class);
    }

    public function hasOpenDispute(): bool
    {
        return $this->disputes()->where('status', CommissionDispute::STATUS_OPEN)->exists();
    }
}
