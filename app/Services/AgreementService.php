<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\AgreementInstallment;
use App\Models\CommercialContract;
use App\Models\ContractVersion;
use App\Models\Debt;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Negotiation workflow: promise → (approval) → signed agreement.
 *
 * Invariants:
 * - Promise, signed agreement and confirmed payment are distinct states. No
 *   method here settles a debt, writes paid amounts or creates commission;
 *   STATUS_COMPLETED and installment payments belong to Phase 7.
 * - Original debt_installments are never touched; the agreement stores its
 *   own snapshot of the debt and its own schedule.
 * - Discount/installment/entry limits come from the school's effective
 *   contract version (approval_rules). A missing limit is never assumed:
 *   the proposal goes to manager approval instead.
 * - At most one open agreement per debt.
 */
class AgreementService
{
    /** approval_rules keys read from ContractVersion (values are integers). */
    public const RULE_MAX_DISCOUNT_BPS = 'max_discount_bps';

    public const RULE_MAX_INSTALLMENTS = 'max_installments';

    public const RULE_MIN_ENTRY_BPS = 'min_entry_bps';

    /** Roles allowed to approve/reject proposals outside the authorized limits. */
    public const APPROVER_ROLES = ['super_admin', 'superadmin', 'manager'];

    /** Debt statuses where a negotiation may be opened. */
    private const NEGOTIABLE_DEBT_STATUSES = [
        Debt::STATUS_ACTIVE_COLLECTION,
        Debt::STATUS_NEGOTIATING,
    ];

    public function __construct(private readonly DebtLifecycleService $lifecycle) {}

    /**
     * School-authorized limits for a debt, from its effective contract version.
     *
     * @return array{version: ?ContractVersion, max_discount_bps: ?int, max_installments: ?int, min_entry_bps: ?int}
     */
    public function authorizedLimits(Debt $debt): array
    {
        $version = $this->resolveContractVersion($debt);
        $rules = $version?->approval_rules ?? [];

        // KeyValue fields store strings; blank or non-numeric means "not configured".
        $int = static fn (string $key): ?int => isset($rules[$key]) && is_numeric($rules[$key])
            ? (int) $rules[$key]
            : null;

        return [
            'version' => $version,
            'max_discount_bps' => $int(self::RULE_MAX_DISCOUNT_BPS),
            'max_installments' => $int(self::RULE_MAX_INSTALLMENTS),
            'min_entry_bps' => $int(self::RULE_MIN_ENTRY_BPS),
        ];
    }

    /**
     * Open a promise or a formal agreement proposal for a debt.
     *
     * @param  array{kind: string, discount_cents?: int, entry_amount_cents?: int, installments_count?: int, first_due_date: string|\DateTimeInterface, notes?: ?string}  $terms
     */
    public function propose(Debt $debt, array $terms, User $actor): Agreement
    {
        $this->assertOperator($actor);

        $kind = (string) ($terms['kind'] ?? '');
        if (! array_key_exists($kind, Agreement::KINDS)) {
            throw new InvalidArgumentException("Tipo de acordo inválido: {$kind}.");
        }

        return DB::transaction(function () use ($debt, $terms, $kind, $actor): Agreement {
            // Lock the debt row so concurrent proposals cannot both pass the "one open agreement" check.
            $debt = Debt::query()->whereKey($debt->getKey())->lockForUpdate()->firstOrFail();

            $this->assertNegotiable($debt);

            $open = $debt->agreements()->open()->lockForUpdate()->get();

            if ($open->contains(fn (Agreement $a): bool => $a->kind === Agreement::KIND_AGREEMENT)) {
                throw new DomainException('Já existe um acordo formal em aberto para esta dívida.');
            }

            if ($kind === Agreement::KIND_PROMISE && $open->isNotEmpty()) {
                throw new DomainException('Já existe uma promessa de pagamento em aberto para esta dívida.');
            }

            $originalTotal = $debt->totalAmountCents();
            $discount = (int) ($terms['discount_cents'] ?? 0);
            $firstDue = CarbonImmutable::parse($terms['first_due_date'])->startOfDay();

            // A promise is a single payment of the negotiated total.
            if ($kind === Agreement::KIND_PROMISE) {
                $entry = 0;
                $installments = 1;
            } else {
                $entry = (int) ($terms['entry_amount_cents'] ?? 0);
                $installments = (int) ($terms['installments_count'] ?? 0);
            }

            $negotiated = $originalTotal - $discount;
            $this->assertValidTerms($originalTotal, $discount, $negotiated, $entry, $installments, $firstDue);

            $limits = $this->authorizedLimits($debt);
            $reasons = $this->limitViolations($limits, $originalTotal, $discount, $negotiated, $entry, $installments);

            // A formal agreement supersedes an open promise.
            foreach ($open as $promise) {
                $this->close($promise, Agreement::STATUS_CANCELLED, 'Substituída por acordo formal.', $actor, revertDebt: false);
            }

            $agreement = $debt->agreements()->create([
                'contract_version_id' => $limits['version']?->getKey(),
                'kind' => $kind,
                'status' => $reasons === [] ? Agreement::STATUS_APPROVED : Agreement::STATUS_PENDING_APPROVAL,
                'original_principal_cents' => $debt->principal_cents,
                'original_interest_cents' => $debt->interest_cents,
                'original_fine_cents' => $debt->fine_cents,
                'original_correction_cents' => $debt->correction_cents,
                'discount_cents' => $discount,
                'negotiated_total_cents' => $negotiated,
                'entry_amount_cents' => $entry,
                'installments_count' => $installments,
                'first_due_date' => $firstDue->toDateString(),
                'requires_approval' => $reasons !== [],
                'approval_reasons' => $reasons ?: null,
                'created_by' => $actor->getKey(),
                'notes' => $terms['notes'] ?? null,
            ]);

            foreach (self::buildSchedule($negotiated, $entry, $installments, $firstDue) as $row) {
                $agreement->installments()->create([...$row, 'status' => AgreementInstallment::STATUS_OPEN]);
            }

            if ($debt->status === Debt::STATUS_ACTIVE_COLLECTION) {
                $this->lifecycle->transition($debt, Debt::STATUS_NEGOTIATING, $actor, 'Negociação aberta.');
            }

            AuditLogger::log(
                event: 'agreement_proposed',
                auditable: $agreement,
                newValues: $agreement->only(['debt_id', 'kind', 'status', 'discount_cents', 'negotiated_total_cents', 'entry_amount_cents', 'installments_count']),
                metadata: array_filter(['actor_id' => $actor->getKey(), 'approval_reasons' => $reasons ?: null]),
            );

            return $agreement->load('installments');
        });
    }

    /**
     * Manager approval for a proposal outside the authorized limits.
     * Separation of duties: the proposer cannot approve their own proposal.
     */
    public function approve(Agreement $agreement, User $approver, ?string $notes = null): Agreement
    {
        $this->assertCanDecide($agreement, $approver);

        return DB::transaction(function () use ($agreement, $approver, $notes): Agreement {
            $agreement->update([
                'status' => Agreement::STATUS_APPROVED,
                'approved_by' => $approver->getKey(),
                'approved_at' => now(),
                'decision_notes' => $notes,
            ]);

            AuditLogger::log(
                event: 'agreement_approved',
                auditable: $agreement,
                oldValues: ['status' => Agreement::STATUS_PENDING_APPROVAL],
                newValues: ['status' => Agreement::STATUS_APPROVED],
                metadata: array_filter(['actor_id' => $approver->getKey(), 'notes' => $notes]),
            );

            return $agreement->refresh();
        });
    }

    public function reject(Agreement $agreement, User $approver, string $reason): Agreement
    {
        $this->assertCanDecide($agreement, $approver);

        return DB::transaction(function () use ($agreement, $approver, $reason): Agreement {
            $agreement->update([
                'approved_by' => $approver->getKey(),
                'approved_at' => now(),
                'decision_notes' => $reason,
            ]);

            return $this->close($agreement, Agreement::STATUS_REJECTED, $reason, $approver);
        });
    }

    /**
     * Record the guardian's acceptance of a formal agreement.
     *
     * Signing moves the debt to "agreed" but does NOT settle it: the debt is
     * only settled after Phase 7 confirms the actual payments.
     *
     * @param  array{acceptance_channel: string, accepted_at: string|\DateTimeInterface, acceptance_evidence_path: string, acceptance_evidence_original_name?: ?string}  $acceptance
     */
    public function sign(Agreement $agreement, array $acceptance, User $actor): Agreement
    {
        $this->assertOperator($actor);

        if ($agreement->kind !== Agreement::KIND_AGREEMENT) {
            throw new DomainException('Promessas de pagamento não são assinadas. Formalize um acordo.');
        }

        if ($agreement->status !== Agreement::STATUS_APPROVED) {
            throw new DomainException('Somente acordos aprovados podem ser assinados.');
        }

        $channel = (string) ($acceptance['acceptance_channel'] ?? '');
        if (! array_key_exists($channel, Agreement::ACCEPTANCE_CHANNELS)) {
            throw new InvalidArgumentException('Canal de aceite inválido.');
        }

        if (blank($acceptance['acceptance_evidence_path'] ?? null)) {
            throw new DomainException('Anexe a evidência do aceite antes de registrar a assinatura.');
        }

        $acceptedAt = CarbonImmutable::parse($acceptance['accepted_at']);
        if ($acceptedAt->isFuture()) {
            throw new DomainException('A data do aceite não pode estar no futuro.');
        }

        return DB::transaction(function () use ($agreement, $acceptance, $channel, $acceptedAt, $actor): Agreement {
            $debt = Debt::query()->whereKey($agreement->debt_id)->lockForUpdate()->firstOrFail();

            if ($debt->isCollectionPaused()) {
                throw new DomainException('Cobrança pausada nesta dívida. Resolva a retenção antes de assinar o acordo.');
            }

            $agreement->update([
                'status' => Agreement::STATUS_SIGNED,
                'accepted_at' => $acceptedAt,
                'acceptance_channel' => $channel,
                'acceptance_evidence_path' => $acceptance['acceptance_evidence_path'],
                'acceptance_evidence_original_name' => $acceptance['acceptance_evidence_original_name'] ?? null,
                'signed_recorded_by' => $actor->getKey(),
            ]);

            if ($this->lifecycle->canTransition($debt, Debt::STATUS_AGREED)) {
                $this->lifecycle->transition($debt, Debt::STATUS_AGREED, $actor, 'Acordo assinado.');
            }

            AuditLogger::log(
                event: 'agreement_signed',
                auditable: $agreement,
                oldValues: ['status' => Agreement::STATUS_APPROVED],
                newValues: ['status' => Agreement::STATUS_SIGNED, 'acceptance_channel' => $channel],
                metadata: ['actor_id' => $actor->getKey()],
            );

            return $agreement->refresh();
        });
    }

    /** Guardian failed to honor the promise or agreement. */
    public function markBroken(Agreement $agreement, string $reason, User $actor): Agreement
    {
        $this->assertOperator($actor);

        if (! in_array($agreement->status, [Agreement::STATUS_APPROVED, Agreement::STATUS_SIGNED], true)) {
            throw new DomainException('Somente promessas ou acordos vigentes podem ser marcados como quebrados.');
        }

        return DB::transaction(fn (): Agreement => $this->close($agreement, Agreement::STATUS_BROKEN, $reason, $actor));
    }

    public function cancel(Agreement $agreement, string $reason, User $actor): Agreement
    {
        $this->assertOperator($actor);

        if (! $agreement->isOpen()) {
            throw new DomainException('Este acordo já está encerrado.');
        }

        return DB::transaction(fn (): Agreement => $this->close($agreement, Agreement::STATUS_CANCELLED, $reason, $actor));
    }

    /**
     * Split the negotiated total into an optional entry (#0) plus N monthly
     * installments. The cent remainder goes to the last installment so the
     * schedule always sums exactly to the negotiated total.
     *
     * @return list<array{installment_number: int, due_date: string, amount_cents: int}>
     */
    public static function buildSchedule(int $negotiatedCents, int $entryCents, int $installments, CarbonImmutable $firstDue): array
    {
        $rows = [];

        if ($entryCents > 0) {
            $rows[] = ['installment_number' => 0, 'due_date' => $firstDue->toDateString(), 'amount_cents' => $entryCents];
        }

        $remaining = $negotiatedCents - $entryCents;
        if ($installments < 1 || $remaining <= 0) {
            return $rows;
        }

        $base = intdiv($remaining, $installments);
        $offset = $entryCents > 0 ? 1 : 0; // first installment falls a month after the entry

        for ($i = 1; $i <= $installments; $i++) {
            $rows[] = [
                'installment_number' => $i,
                'due_date' => $firstDue->addMonthsNoOverflow($i - 1 + $offset)->toDateString(),
                'amount_cents' => $i === $installments ? $remaining - $base * ($installments - 1) : $base,
            ];
        }

        return $rows;
    }

    /**
     * Human-readable reasons why the terms exceed (or cannot be checked
     * against) the authorized limits. Empty list = within limits.
     *
     * @param  array{version: ?ContractVersion, max_discount_bps: ?int, max_installments: ?int, min_entry_bps: ?int}  $limits
     * @return list<string>
     */
    public function limitViolations(array $limits, int $originalTotal, int $discount, int $negotiated, int $entry, int $installments): array
    {
        $reasons = [];

        if ($limits['version'] === null) {
            return ['Nenhum contrato comercial vigente com regras de aprovação para esta escola.'];
        }

        if ($discount > 0) {
            // Round up so a discount just over the cap is never rounded into it.
            $discountBps = intdiv($discount * 10000 + $originalTotal - 1, $originalTotal);

            if ($limits['max_discount_bps'] === null) {
                $reasons[] = 'Desconto sem limite configurado no contrato.';
            } elseif ($discountBps > $limits['max_discount_bps']) {
                $reasons[] = sprintf('Desconto de %s excede o limite autorizado de %s.', self::bpsLabel($discountBps), self::bpsLabel($limits['max_discount_bps']));
            }
        }

        if ($installments > 1) {
            if ($limits['max_installments'] === null) {
                $reasons[] = 'Parcelamento sem limite configurado no contrato.';
            } elseif ($installments > $limits['max_installments']) {
                $reasons[] = "{$installments} parcelas excedem o máximo autorizado de {$limits['max_installments']}.";
            }
        }

        // Minimum entry only applies when payment is split (2+ payments), and only when the contract defines it.
        $paymentsCount = ($entry > 0 ? 1 : 0) + $installments;
        if ($limits['min_entry_bps'] !== null && $paymentsCount > 1) {
            $entryBps = intdiv($entry * 10000, $negotiated);

            if ($entryBps < $limits['min_entry_bps']) {
                $reasons[] = sprintf('Entrada de %s abaixo do mínimo autorizado de %s.', self::bpsLabel($entryBps), self::bpsLabel($limits['min_entry_bps']));
            }
        }

        return $reasons;
    }

    /**
     * Effective contract version for the debt's school: a school-level active
     * contract wins over a mantenedora-level one.
     */
    private function resolveContractVersion(Debt $debt): ?ContractVersion
    {
        $school = $debt->school;

        $contract = CommercialContract::query()
            ->where('status', 'active')
            ->where(function ($q) use ($school): void {
                $q->where('school_id', $school->getKey());

                if ($school->legal_entity_id !== null) {
                    $q->orWhere(fn ($q) => $q->whereNull('school_id')->where('legal_entity_id', $school->legal_entity_id));
                }
            })
            ->orderByRaw('school_id IS NULL') // school-specific first
            ->first();

        return $contract
            ? app(ContractVersioningService::class)->resolveEffectiveVersion($contract)
            : null;
    }

    /**
     * Close an open agreement and return the debt to active collection when
     * nothing else is open. If a hold blocks that transition, the debt keeps
     * its status and the hold must be resolved first. $revertDebt=false is
     * used when a promise is superseded, to avoid flapping the debt status.
     */
    private function close(Agreement $agreement, string $status, string $reason, User $actor, bool $revertDebt = true): Agreement
    {
        $old = $agreement->status;

        $agreement->update([
            'status' => $status,
            'closed_at' => now(),
            'close_reason' => $reason,
        ]);

        $agreement->installments()
            ->where('status', AgreementInstallment::STATUS_OPEN)
            ->update(['status' => AgreementInstallment::STATUS_CANCELLED]);

        $debt = $agreement->debt()->first();

        if ($revertDebt
            && ! $debt->agreements()->open()->exists()
            && in_array($debt->status, [Debt::STATUS_NEGOTIATING, Debt::STATUS_AGREED], true)
            && $this->lifecycle->canTransition($debt, Debt::STATUS_ACTIVE_COLLECTION)) {
            $this->lifecycle->transition($debt, Debt::STATUS_ACTIVE_COLLECTION, $actor, "Acordo encerrado: {$reason}");
        }

        AuditLogger::log(
            event: 'agreement_closed',
            auditable: $agreement,
            oldValues: ['status' => $old],
            newValues: ['status' => $status],
            metadata: ['actor_id' => $actor->getKey(), 'reason' => $reason],
        );

        return $agreement->refresh();
    }

    private function assertNegotiable(Debt $debt): void
    {
        if ($debt->isCollectionPaused()) {
            throw new DomainException('Cobrança pausada nesta dívida (contestação, suspensão ou pagamento em verificação). Não é possível negociar.');
        }

        if (! in_array($debt->status, self::NEGOTIABLE_DEBT_STATUSES, true)) {
            $label = Debt::STATUSES[$debt->status] ?? $debt->status;
            throw new DomainException("Não é possível negociar uma dívida no status '{$label}'.");
        }
    }

    private function assertValidTerms(int $originalTotal, int $discount, int $negotiated, int $entry, int $installments, CarbonImmutable $firstDue): void
    {
        if ($originalTotal <= 0) {
            throw new DomainException('A dívida não possui saldo a negociar.');
        }
        if ($discount < 0 || $discount >= $originalTotal) {
            throw new DomainException('O desconto deve ser maior ou igual a zero e menor que o valor original.');
        }
        if ($entry < 0 || $entry > $negotiated) {
            throw new DomainException('A entrada deve estar entre zero e o valor negociado.');
        }
        if ($installments < 0) {
            throw new DomainException('Quantidade de parcelas inválida.');
        }
        if ($negotiated - $entry > 0 && $installments === 0) {
            throw new DomainException('Informe ao menos uma parcela para o saldo restante após a entrada.');
        }
        if ($negotiated - $entry === 0 && $installments > 0) {
            throw new DomainException('A entrada já quita o valor negociado; não informe parcelas.');
        }
        if ($firstDue->lt(CarbonImmutable::today())) {
            throw new DomainException('O primeiro vencimento não pode estar no passado.');
        }
    }

    private function assertOperator(User $actor): void
    {
        if ($actor->isSchoolScoped()) {
            throw new DomainException('Usuários da escola têm acesso somente leitura às negociações.');
        }
    }

    private function assertCanDecide(Agreement $agreement, User $approver): void
    {
        if ($agreement->status !== Agreement::STATUS_PENDING_APPROVAL) {
            throw new DomainException('Este acordo não está aguardando aprovação.');
        }

        if ($approver->isSchoolScoped() || ! $approver->hasAnyRole(self::APPROVER_ROLES)) {
            throw new DomainException('Somente gestores podem aprovar acordos fora dos limites autorizados.');
        }

        if ((int) $agreement->created_by === (int) $approver->getKey()) {
            throw new DomainException('Quem propôs o acordo não pode aprová-lo (segregação de funções).');
        }
    }

    private static function bpsLabel(int $bps): string
    {
        return number_format($bps / 100, 2, ',', '.').'%';
    }
}
