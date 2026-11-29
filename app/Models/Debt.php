<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Debt extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    public const STATUS_IMPORTED = 'imported';

    public const STATUS_PENDING_VERIFICATION = 'pending_verification';

    public const STATUS_READY_FOR_COLLECTION = 'ready_for_collection';

    public const STATUS_ACTIVE_COLLECTION = 'active_collection';

    public const STATUS_NEGOTIATING = 'negotiating';

    public const STATUS_AGREED = 'agreed';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_WRITTEN_OFF = 'written_off';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_IMPORTED => 'Importada',
        self::STATUS_PENDING_VERIFICATION => 'Aguardando Verificação',
        self::STATUS_READY_FOR_COLLECTION => 'Pronta para Cobrança',
        self::STATUS_ACTIVE_COLLECTION => 'Em Cobrança Ativa',
        self::STATUS_NEGOTIATING => 'Em Negociação',
        self::STATUS_AGREED => 'Com Acordo',
        self::STATUS_SETTLED => 'Quitada',
        self::STATUS_WRITTEN_OFF => 'Baixada / Encerrada',
    ];

    protected $fillable = [
        'school_id',
        'student_id',
        'guardian_id',
        'enrollment_contract_id',
        'external_reference',
        'principal_cents',
        'interest_cents',
        'fine_cents',
        'correction_cents',
        'status',
        'is_disputed',
        'is_suspended',
        'under_payment_verification',
        'notes',
    ];

    protected $casts = [
        'principal_cents' => 'integer',
        'interest_cents' => 'integer',
        'fine_cents' => 'integer',
        'correction_cents' => 'integer',
        'is_disputed' => 'boolean',
        'is_suspended' => 'boolean',
        'under_payment_verification' => 'boolean',
    ];

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    public function enrollmentContract(): BelongsTo
    {
        return $this->belongsTo(EnrollmentContract::class);
    }

    public function installments(): HasMany
    {
        return $this->hasMany(DebtInstallment::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(DebtAssignment::class);
    }

    public function activeAssignment(): HasOne
    {
        return $this->hasOne(DebtAssignment::class)->whereNull('ended_at');
    }

    public function collectionActions(): HasMany
    {
        return $this->hasMany(CollectionAction::class);
    }

    public function publicCollectionActions(): HasMany
    {
        return $this->hasMany(CollectionAction::class)->where('is_internal', false);
    }

    public function collectionTasks(): HasMany
    {
        return $this->hasMany(CollectionTask::class);
    }

    public function agreements(): HasMany
    {
        return $this->hasMany(Agreement::class);
    }

    /** Charges covering this debt; pivot amount_cents is this debt's share. */
    public function paymentCharges(): BelongsToMany
    {
        return $this->belongsToMany(PaymentCharge::class, 'payment_charge_items')
            ->withPivot(['amount_cents', 'agreement_installment_id', 'position'])
            ->withTimestamps();
    }

    public function serasaRecords(): HasMany
    {
        return $this->hasMany(SerasaRecord::class);
    }

    public function extrajudicialNotices(): HasMany
    {
        return $this->hasMany(ExtrajudicialNotice::class);
    }

    public function judicialCases(): HasMany
    {
        return $this->hasMany(JudicialCase::class);
    }

    public function externalPaymentReports(): HasMany
    {
        return $this->hasMany(ExternalPaymentReport::class);
    }

    /** Open balance: original installments, or the debt total minus payments against it when none exist. */
    public function remainingCents(): int
    {
        $installments = $this->installments()->get();

        return $installments->isEmpty()
            ? max(0, $this->totalAmountCents() - $this->paidAgainstTotalCents())
            : (int) $installments->sum(fn (DebtInstallment $i) => $i->remainingCents());
    }

    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /**
     * Agreement that payments should go to: a signed formal agreement or an
     * approved promise. Null means payments go to the original installments.
     */
    public function activeAgreement(): ?Agreement
    {
        return $this->agreements()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('kind', Agreement::KIND_AGREEMENT)->where('status', Agreement::STATUS_SIGNED))
                ->orWhere(fn (Builder $q) => $q->where('kind', Agreement::KIND_PROMISE)->where('status', Agreement::STATUS_APPROVED)))
            ->latest('id')
            ->first();
    }

    /**
     * Net cents applied against the debt total (allocations without an
     * installment, used only for debts imported without installments).
     */
    public function paidAgainstTotalCents(): int
    {
        return (int) $this->paymentAllocations()
            ->whereNull('debt_installment_id')
            ->whereNull('agreement_installment_id')
            ->sum('amount_cents');
    }

    public function totalAmountCents(): int
    {
        return (int) $this->principal_cents
            + (int) $this->interest_cents
            + (int) $this->fine_cents
            + (int) $this->correction_cents;
    }

    /**
     * Any active operational hold pauses collection activity.
     */
    public function isCollectionPaused(): bool
    {
        return (bool) ($this->is_disputed || $this->is_suspended || $this->under_payment_verification);
    }

    public function scopeForUser(Builder $query, User $user): Builder
    {
        if (! $user->isSchoolScoped()) {
            return $query;
        }

        return $query->whereIn('school_id', $user->schools()->select('schools.id'));
    }

    public function scopeAssignedTo(Builder $query, User $collector): Builder
    {
        return $query->whereHas(
            'activeAssignment',
            fn (Builder $q) => $q->where('collector_id', $collector->getKey()),
        );
    }
}
