<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * School/mantenedora beneficiary account at the PSP (Option A: funds go
 * straight to the school). Only verified accounts may receive charges.
 */
class SchoolPaymentAccount extends Model
{
    use Auditable;

    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SUSPENDED = 'suspended';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_PENDING => 'Aguardando verificação',
        self::STATUS_VERIFIED => 'Verificada',
        self::STATUS_REJECTED => 'Reprovada',
        self::STATUS_SUSPENDED => 'Suspensa',
    ];

    protected $fillable = [
        'legal_entity_id', 'school_id', 'provider', 'provider_account_ref', 'beneficiary_name',
        'beneficiary_document', 'verification_status', 'verified_by', 'verified_at', 'notes',
    ];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime'];
    }

    /**
     * Changing who receives the money invalidates a previous verification:
     * the account must be verified again before new charges.
     */
    protected static function booted(): void
    {
        static::updating(function (self $account): void {
            if ($account->isDirty(['provider', 'provider_account_ref', 'beneficiary_document', 'beneficiary_name', 'school_id', 'legal_entity_id'])
                && ! $account->isDirty('verification_status')) {
                $account->verification_status = self::STATUS_PENDING;
                $account->verified_by = null;
                $account->verified_at = null;
            }
        });
    }

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function charges(): HasMany
    {
        return $this->hasMany(PaymentCharge::class);
    }

    public function isVerified(): bool
    {
        return $this->verification_status === self::STATUS_VERIFIED;
    }

    /** Whether this account may receive money for the given school's debts. */
    public function coversSchool(School $school): bool
    {
        if ($this->school_id !== null) {
            return (int) $this->school_id === (int) $school->getKey();
        }

        return $this->legal_entity_id !== null && (int) $this->legal_entity_id === (int) $school->legal_entity_id;
    }
}
