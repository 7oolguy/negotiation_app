<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Immutable snapshot of commercial contract rules (fee rates for the
 * administrative and the judicial stage, debt components the fee applies to,
 * whether direct payments at the school earn a fee, billing cycle, and
 * negotiation limits).
 *
 * All money values are stored in integer centavos and rates in basis points
 * (100 bps = 1%) to avoid floating-point rounding errors.
 */
class ContractVersion extends Model
{
    use HasFactory;

    // Append-only table: no updated_at column exists.
    public $timestamps = false;

    protected $fillable = [
        'commercial_contract_id',
        'version_number',
        'effective_from',
        'effective_to',
        'rate_type',
        'rate_bps',
        'judicial_rate_bps',
        'fixed_fee_cents',
        'rate_tiers',
        'eligible_components',
        'fee_on_direct_payments',
        'billing_closing_day',
        'approval_rules',
        'created_by',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'rate_bps' => 'integer',
            'judicial_rate_bps' => 'integer',
            'fee_on_direct_payments' => 'boolean',
            'fixed_fee_cents' => 'integer',
            'rate_tiers' => 'array',
            'eligible_components' => 'array',
            'billing_closing_day' => 'integer',
            'approval_rules' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Block Eloquent updates and deletes so historic commission calculations
     * always reference an unaltered rule snapshot.
     */
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Contract versions are immutable and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Contract versions are immutable and cannot be deleted.');
        });
    }

    public function commercialContract(): BelongsTo
    {
        return $this->belongsTo(CommercialContract::class);
    }

    /**
     * User who authored this contract version.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
