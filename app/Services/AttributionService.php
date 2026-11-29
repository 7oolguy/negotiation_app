<?php

namespace App\Services;

use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Models\CommissionDispute;
use App\Models\CommissionEntry;
use App\Models\ContractVersion;
use App\Models\PaymentAllocation;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Manual-review attribution and the commission ledger.
 *
 * Until the commercial terms are defined (context §3.4) nothing is automatic:
 * - every recovered allocation waits for a finance reviewer;
 * - attributing requires citing documented collection actions on the same
 *   debt, done before the payment; which actions qualify is the reviewer's call;
 * - the commission base is chosen by the reviewer (eligible components and
 *   discounts are contract-specific and not modelled yet);
 * - only percentage contracts can be calculated; fixed/tiered or missing rates
 *   block the calculation instead of guessing.
 * Rounding: commission = floor(base × rate_bps / 10000), i.e. never above the
 * exact value. Pending legal/accounting confirmation.
 */
class AttributionService
{
    public const REASON_REFUND = 'Estorno do pagamento.';

    public const REASON_DISPUTE = 'Contestação procedente: comissão cancelada.';

    public function __construct(private readonly ContractVersioningService $contracts) {}

    /**
     * @param  list<int>  $collectionActionIds  evidence (required when attributing)
     */
    public function decide(
        AttributionDecision $decision,
        bool $attributed,
        User $reviewer,
        string $reason,
        array $collectionActionIds = [],
        ?int $eligibleCents = null,
    ): AttributionDecision {
        $this->assertFinance($reviewer);

        if (blank($reason)) {
            throw new DomainException('Informe a justificativa da decisão.');
        }

        return DB::transaction(function () use ($decision, $attributed, $reviewer, $reason, $collectionActionIds, $eligibleCents): AttributionDecision {
            $decision = AttributionDecision::whereKey($decision->getKey())->lockForUpdate()->firstOrFail();

            if ($decision->status !== AttributionDecision::STATUS_PENDING) {
                throw new DomainException('Esta atribuição já foi decidida.');
            }

            $allocation = $decision->allocation()->with('transaction', 'debt.school')->firstOrFail();
            $paidAt = $allocation->transaction->paid_at;
            $version = $this->contracts->resolveForSchool($allocation->debt->school, $paidAt);

            if (! $attributed) {
                $decision->update([
                    'status' => AttributionDecision::STATUS_NOT_ATTRIBUTED,
                    'contract_version_id' => $version?->getKey(),
                    'reason' => $reason,
                    'decided_by' => $reviewer->getKey(),
                    'decided_at' => now(),
                ]);

                return $decision->refresh();
            }

            $net = $allocation->amount_cents - $allocation->reversedCents();
            if ($net <= 0) {
                throw new DomainException('O valor deste pagamento já foi estornado; não há o que atribuir.');
            }

            $rate = $this->percentageRate($version);
            $eligible = $eligibleCents ?? $net;
            if ($eligible <= 0 || $eligible > $net) {
                throw new DomainException('A base de comissão deve ser positiva e no máximo o valor recebido.');
            }

            $actions = CollectionAction::query()
                ->whereKey($collectionActionIds)
                ->where('debt_id', $allocation->debt_id)
                ->where('acted_at', '<=', $paidAt)
                ->pluck('id');

            if ($actions->isEmpty() || $actions->count() !== count(array_unique($collectionActionIds))) {
                throw new DomainException('Cite ao menos uma ação de cobrança desta dívida, registrada antes do pagamento.');
            }

            $decision->update([
                'status' => AttributionDecision::STATUS_ATTRIBUTED,
                'contract_version_id' => $version->getKey(),
                'eligible_cents' => $eligible,
                'reason' => $reason,
                'decided_by' => $reviewer->getKey(),
                'decided_at' => now(),
            ]);
            $decision->evidence()->attach($actions->all());

            CommissionEntry::create([
                'school_id' => $allocation->debt->school_id,
                'debt_id' => $allocation->debt_id,
                'attribution_decision_id' => $decision->getKey(),
                'contract_version_id' => $version->getKey(),
                'type' => CommissionEntry::TYPE_COMMISSION,
                'base_cents' => $eligible,
                'rate_bps' => $rate,
                'amount_cents' => intdiv($eligible * $rate, 10000),
                'created_by' => $reviewer->getKey(),
            ]);

            return $decision->refresh();
        });
    }

    /**
     * A refund reversed part of an allocation: reverse the matching share of
     * its commission. Cumulative math so a full refund nets exactly to zero.
     */
    public function handleReversal(PaymentAllocation $reversal): void
    {
        $original = PaymentAllocation::with('attributionDecision')->find($reversal->reverses_allocation_id);
        $decision = $original?->attributionDecision;

        if ($decision?->status !== AttributionDecision::STATUS_ATTRIBUTED) {
            return; // pending decisions are reviewed on the net amount; nothing was earned otherwise
        }

        $entry = $decision->commissionEntries()->where('type', CommissionEntry::TYPE_COMMISSION)->lockForUpdate()->first();
        if ($entry === null) {
            return;
        }

        $reversedCents = min($original->amount_cents, $original->reversedCents());
        // Share of the commission base that the refunded money represents.
        $baseTarget = intdiv($reversedCents * $entry->base_cents, $original->amount_cents);
        $amountTarget = intdiv($baseTarget * $entry->rate_bps, 10000);
        if ($reversedCents >= $original->amount_cents) {
            [$baseTarget, $amountTarget] = [$entry->base_cents, $entry->amount_cents];
        }

        // Refund reversals are negative, so target + sum = what still has to be reversed.
        $amountDelta = $amountTarget + (int) $entry->reversals()->where('reason', self::REASON_REFUND)->sum('amount_cents');
        $baseDelta = $baseTarget + (int) $entry->reversals()->where('reason', self::REASON_REFUND)->sum('base_cents');

        // Never reverse more than what is still standing (a cancelled dispute may have reversed it already).
        $amountDelta = min($amountDelta, $entry->amount_cents + (int) $entry->reversals()->sum('amount_cents'));
        $baseDelta = min($baseDelta, $entry->base_cents + (int) $entry->reversals()->sum('base_cents'));

        if ($amountDelta > 0 || $baseDelta > 0) {
            $this->reverse($entry, $baseDelta, $amountDelta, self::REASON_REFUND, null);
        }
    }

    /** Schools (for their own commissions) and finance can contest a commission. */
    public function openDispute(CommissionEntry $entry, string $reason, User $user): CommissionDispute
    {
        $isFinance = ! $user->isSchoolScoped() && $user->hasAnyRole(PaymentReconciliationService::FINANCE_ROLES);
        $isOwnSchool = $user->isSchoolScoped() && $user->canAccessSchoolId((int) $entry->school_id);

        if (! $isFinance && ! $isOwnSchool) {
            throw new DomainException('Sem permissão para contestar esta comissão.');
        }
        if ($entry->type !== CommissionEntry::TYPE_COMMISSION) {
            throw new DomainException('Somente lançamentos de comissão podem ser contestados.');
        }
        if (blank($reason)) {
            throw new DomainException('Informe o motivo da contestação.');
        }
        if ($entry->hasOpenDispute()) {
            throw new DomainException('Já existe uma contestação aberta para esta comissão.');
        }

        return CommissionDispute::create([
            'commission_entry_id' => $entry->getKey(),
            'status' => CommissionDispute::STATUS_OPEN,
            'reason' => $reason,
            'opened_by' => $user->getKey(),
        ]);
    }

    /**
     * Upheld: the commission is invoiceable again. Cancelled: a reversal entry
     * zeroes what is still standing (a credit if it was already invoiced).
     */
    public function resolveDispute(CommissionDispute $dispute, bool $upheld, string $resolution, User $reviewer): CommissionDispute
    {
        $this->assertFinance($reviewer);

        if (blank($resolution)) {
            throw new DomainException('Informe a resolução.');
        }

        return DB::transaction(function () use ($dispute, $upheld, $resolution, $reviewer): CommissionDispute {
            $dispute = CommissionDispute::whereKey($dispute->getKey())->lockForUpdate()->firstOrFail();

            if ($dispute->status !== CommissionDispute::STATUS_OPEN) {
                throw new DomainException('Esta contestação já foi resolvida.');
            }

            if (! $upheld) {
                $entry = $dispute->entry;
                $standingAmount = $entry->amount_cents + (int) $entry->reversals()->sum('amount_cents');
                $standingBase = $entry->base_cents + (int) $entry->reversals()->sum('base_cents');

                if ($standingAmount > 0 || $standingBase > 0) {
                    $this->reverse($entry, $standingBase, $standingAmount, self::REASON_DISPUTE, $reviewer);
                }
            }

            $dispute->update([
                'status' => $upheld ? CommissionDispute::STATUS_UPHELD : CommissionDispute::STATUS_CANCELLED,
                'resolution' => $resolution,
                'resolved_by' => $reviewer->getKey(),
                'resolved_at' => now(),
            ]);

            return $dispute->refresh();
        });
    }

    private function reverse(CommissionEntry $entry, int $baseCents, int $amountCents, string $reason, ?User $actor): CommissionEntry
    {
        return CommissionEntry::create([
            'school_id' => $entry->school_id,
            'debt_id' => $entry->debt_id,
            'attribution_decision_id' => $entry->attribution_decision_id,
            'contract_version_id' => $entry->contract_version_id,
            'reverses_entry_id' => $entry->getKey(),
            'type' => CommissionEntry::TYPE_REVERSAL,
            'base_cents' => -$baseCents,
            'rate_bps' => $entry->rate_bps,
            'amount_cents' => -$amountCents,
            'reason' => $reason,
            'created_by' => $actor?->getKey(),
        ]);
    }

    private function percentageRate(?ContractVersion $version): int
    {
        if ($version === null) {
            throw new DomainException('Nenhuma versão de contrato vigente na data do pagamento; cálculo bloqueado.');
        }
        if ($version->rate_type !== 'percentage' || $version->rate_bps === null) {
            throw new DomainException('O contrato vigente não tem taxa percentual configurada; cálculo bloqueado até a definição comercial.');
        }

        return $version->rate_bps;
    }

    private function assertFinance(User $user): void
    {
        if ($user->isSchoolScoped() || ! $user->hasAnyRole(PaymentReconciliationService::FINANCE_ROLES)) {
            throw new DomainException('Somente o financeiro pode decidir atribuições e contestações.');
        }
    }
}
