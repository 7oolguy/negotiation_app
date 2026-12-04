<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Debt extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    /*
     * Stage (etapa): where the case is on the flowchart line. Moves forward
     * only; not every case goes through every stage (Serasa may be skipped).
     */
    public const STAGE_VERIFICATION = 'verification';

    public const STAGE_COLLECTION = 'collection';

    public const STAGE_SERASA = 'serasa';

    public const STAGE_EXTRAJUDICIAL = 'extrajudicial';

    public const STAGE_JUDICIAL = 'judicial';

    /** In order: the position is what "forward" means. */
    public const STAGES = [
        self::STAGE_VERIFICATION => 'Conferência',
        self::STAGE_COLLECTION => 'Cobrança',
        self::STAGE_SERASA => 'Serasa',
        self::STAGE_EXTRAJUDICIAL => 'Extrajudicial',
        self::STAGE_JUDICIAL => 'Judicial',
    ];

    /* Situation (situação): whether the case is moving. Independent of the stage. */
    public const SITUATION_OPEN = 'open';

    public const SITUATION_SUSPENDED = 'suspended';

    public const SITUATION_SETTLED = 'settled';

    public const SITUATION_CLOSED = 'closed';

    public const SITUATIONS = [
        self::SITUATION_OPEN => 'Em andamento',
        self::SITUATION_SUSPENDED => 'Suspenso',
        self::SITUATION_SETTLED => 'Quitado',
        self::SITUATION_CLOSED => 'Encerrado',
    ];

    public const SUSPENSION_REASONS = [
        'disputed' => 'Contestado pelo responsável',
        'reported_paid' => 'Pagamento informado, aguardando conferência',
        'other' => 'Outro motivo',
    ];

    /** Same as the column defaults, so a freshly created model already knows where it is. */
    protected $attributes = [
        'stage' => self::STAGE_VERIFICATION,
        'situation' => self::SITUATION_OPEN,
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
        'stage',
        'situation',
        'suspension_reason',
        'situation_notes',
        'notes',
    ];

    protected $casts = [
        'principal_cents' => 'integer',
        'interest_cents' => 'integer',
        'fine_cents' => 'integer',
        'correction_cents' => 'integer',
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

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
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

    public function isOpen(): bool
    {
        return $this->situation === self::SITUATION_OPEN;
    }

    public function isSuspended(): bool
    {
        return $this->situation === self::SITUATION_SUSPENDED;
    }

    /** Settled or closed: nothing else happens on the case. */
    public function isFinished(): bool
    {
        return in_array($this->situation, [self::SITUATION_SETTLED, self::SITUATION_CLOSED], true);
    }

    /** Position on the line, to compare stages ("is it past Serasa?"). */
    public static function stageIndex(string $stage): int
    {
        return (int) array_search($stage, array_keys(self::STAGES), true);
    }

    /** Next stage on the line, or null at the end. */
    public function nextStage(): ?string
    {
        return array_keys(self::STAGES)[self::stageIndex($this->stage) + 1] ?? null;
    }

    /**
     * Negotiation is not a stage (it happens at any stage): "agreed" while a
     * signed formal agreement runs; "negotiating" while a proposal waits for
     * approval or signature, or an approved promise to pay runs; else null.
     */
    public function negotiationState(): ?string
    {
        $agreements = $this->relationLoaded('agreements') ? $this->agreements : $this->agreements()->get();

        return match (true) {
            $agreements->contains(fn (Agreement $a) => $a->kind === Agreement::KIND_AGREEMENT && $a->status === Agreement::STATUS_SIGNED) => 'agreed',
            $agreements->contains(fn (Agreement $a) => in_array($a->status, [Agreement::STATUS_PENDING_APPROVAL, Agreement::STATUS_APPROVED], true)) => 'negotiating',
            default => null,
        };
    }

    /**
     * Cases in one of the school-facing statuses (DebtPresenter::portalStatus):
     * same rules, as a query.
     */
    public function scopePortalStatus(Builder $query, string $key): Builder
    {
        $agreed = fn (Builder $q) => $q->whereHas('agreements', fn (Builder $a) => $a->where('kind', Agreement::KIND_AGREEMENT)->where('status', Agreement::STATUS_SIGNED));
        $working = fn (Builder $q) => $q->where('situation', self::SITUATION_OPEN)->where('stage', '!=', self::STAGE_VERIFICATION);

        return match ($key) {
            'paid' => $query->where('situation', self::SITUATION_SETTLED),
            'closed' => $query->where('situation', self::SITUATION_CLOSED),
            'checking' => $query->where(fn (Builder $q) => $q->where('situation', self::SITUATION_SUSPENDED)
                ->orWhere(fn (Builder $q) => $q->where('situation', self::SITUATION_OPEN)->where('stage', self::STAGE_VERIFICATION))),
            'agreed' => $query->where($working)->where($agreed),
            'legal' => $query->where($working)->whereNot($agreed)->whereIn('stage', [self::STAGE_SERASA, self::STAGE_EXTRAJUDICIAL, self::STAGE_JUDICIAL]),
            'collecting' => $query->where($working)->whereNot($agreed)->where('stage', self::STAGE_COLLECTION),
            default => $query,
        };
    }

    /** Cases still being worked (open or suspended). */
    public function scopeUnfinished(Builder $query): Builder
    {
        return $query->whereIn('situation', [self::SITUATION_OPEN, self::SITUATION_SUSPENDED]);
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
