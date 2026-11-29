<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Negotiated settlement for a debt: a payment promise or a formal agreement.
 *
 * State changes go through AgreementService. A promise or signed agreement
 * never settles the debt; STATUS_COMPLETED is reserved for Phase 7 payment
 * reconciliation once every installment is confirmed paid.
 */
class Agreement extends Model
{
    use Auditable, HasFactory;

    public const KIND_PROMISE = 'promise';

    public const KIND_AGREEMENT = 'agreement';

    /** @var array<string, string> */
    public const KINDS = [
        self::KIND_PROMISE => 'Promessa de Pagamento',
        self::KIND_AGREEMENT => 'Acordo Formal',
    ];

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_SIGNED = 'signed';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_BROKEN = 'broken';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REJECTED = 'rejected';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_PENDING_APPROVAL => 'Aguardando Aprovação',
        self::STATUS_APPROVED => 'Aprovado (não assinado)',
        self::STATUS_SIGNED => 'Assinado',
        self::STATUS_COMPLETED => 'Cumprido',
        self::STATUS_BROKEN => 'Quebrado',
        self::STATUS_CANCELLED => 'Cancelado',
        self::STATUS_REJECTED => 'Reprovado',
    ];

    /** Statuses that block opening another agreement on the same debt. */
    public const OPEN_STATUSES = [
        self::STATUS_PENDING_APPROVAL,
        self::STATUS_APPROVED,
        self::STATUS_SIGNED,
    ];

    /** @var array<string, string> */
    public const ACCEPTANCE_CHANNELS = [
        'in_person' => 'Presencial (assinatura física)',
        'e_signature' => 'Assinatura eletrônica',
        'whatsapp' => 'WhatsApp',
        'email' => 'E-mail',
        'phone_recorded' => 'Ligação gravada',
    ];

    protected $fillable = [
        'debt_id',
        'contract_version_id',
        'kind',
        'status',
        'original_principal_cents',
        'original_interest_cents',
        'original_fine_cents',
        'original_correction_cents',
        'discount_cents',
        'negotiated_total_cents',
        'entry_amount_cents',
        'installments_count',
        'first_due_date',
        'requires_approval',
        'approval_reasons',
        'created_by',
        'approved_by',
        'approved_at',
        'decision_notes',
        'accepted_at',
        'acceptance_channel',
        'acceptance_evidence_path',
        'acceptance_evidence_original_name',
        'signed_recorded_by',
        'closed_at',
        'close_reason',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'original_principal_cents' => 'integer',
            'original_interest_cents' => 'integer',
            'original_fine_cents' => 'integer',
            'original_correction_cents' => 'integer',
            'discount_cents' => 'integer',
            'negotiated_total_cents' => 'integer',
            'entry_amount_cents' => 'integer',
            'installments_count' => 'integer',
            'first_due_date' => 'date',
            'requires_approval' => 'boolean',
            'approval_reasons' => 'array',
            'approved_at' => 'datetime',
            'accepted_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function contractVersion(): BelongsTo
    {
        return $this->belongsTo(ContractVersion::class);
    }

    public function installments(): HasMany
    {
        return $this->hasMany(AgreementInstallment::class)->orderBy('installment_number');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function originalTotalCents(): int
    {
        return $this->original_principal_cents
            + $this->original_interest_cents
            + $this->original_fine_cents
            + $this->original_correction_cents;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function scopeForUser(Builder $query, User $user): Builder
    {
        if (! $user->isSchoolScoped()) {
            return $query;
        }

        return $query->whereHas('debt', fn (Builder $q) => $q->forUser($user));
    }
}
