<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\AgreementInstallment;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use Illuminate\Support\Collection;

/**
 * Applies confirmed money to installments and reverses it on refunds.
 * Callers must run inside a DB transaction.
 *
 * Order of application for a debt:
 *   - active agreement (signed agreement / approved promise): its installments
 *     by number, starting with a specific installment when the charge names one;
 *   - otherwise the original debt installments by due date;
 *   - a debt with no installments at all takes the money against its total
 *     (allocation rows with no installment), capped at what is still owed.
 * A debt is settled only when every target installment (or the total) is fully paid.
 */
class PaymentAllocator
{
    public function __construct(private readonly DebtLifecycleService $lifecycle) {}

    /**
     * Allocate up to $capCents of the transaction to one debt.
     *
     * @return int cents actually allocated
     */
    public function allocateToDebt(PaymentTransaction $transaction, Debt $debt, int $capCents, ?AgreementInstallment $preferred = null): int
    {
        $agreement = $preferred?->agreement;
        if ($agreement === null || ! $this->isActive($agreement)) {
            $agreement = $debt->activeAgreement();
            $preferred = null;
        }

        if ($agreement === null && ! $debt->installments()->exists()) {
            return $this->allocateToDebtTotal($transaction, $debt, $capCents);
        }

        $allocated = 0;

        foreach ($this->targets($debt, $agreement, $preferred) as $target) {
            if ($allocated >= $capCents) {
                break;
            }

            $amount = min($capCents - $allocated, $target->remainingCents());
            if ($amount <= 0) {
                continue;
            }

            PaymentAllocation::create([
                'payment_transaction_id' => $transaction->getKey(),
                'debt_id' => $debt->getKey(),
                'agreement_installment_id' => $target instanceof AgreementInstallment ? $target->getKey() : null,
                'debt_installment_id' => $target instanceof DebtInstallment ? $target->getKey() : null,
                'amount_cents' => $amount,
            ]);

            $this->applyToTarget($target, $amount);
            $allocated += $amount;
        }

        if ($allocated > 0) {
            $this->settleIfFullyPaid($debt->refresh(), $agreement);
        }

        return $allocated;
    }

    /** Whole-debt allocation for debts imported without installments. */
    private function allocateToDebtTotal(PaymentTransaction $transaction, Debt $debt, int $capCents): int
    {
        // Lock the debt row: the "still owed" figure is read and written in the same transaction.
        $debt = Debt::query()->whereKey($debt->getKey())->lockForUpdate()->firstOrFail();
        $amount = min($capCents, max(0, $debt->totalAmountCents() - $debt->paidAgainstTotalCents()));

        if ($amount <= 0) {
            return 0;
        }

        PaymentAllocation::create([
            'payment_transaction_id' => $transaction->getKey(),
            'debt_id' => $debt->getKey(),
            'amount_cents' => $amount,
        ]);

        $this->settleIfFullyPaid($debt, null);

        return $amount;
    }

    /**
     * Reverse up to $amountCents of a payment for a refund: first the payment's
     * unallocated balance, then its allocations newest-first.
     */
    public function reverse(PaymentTransaction $refund, PaymentTransaction $payment, int $amountCents): void
    {
        $remaining = $amountCents;

        $fromUnallocated = min($remaining, $payment->unallocated_cents);
        if ($fromUnallocated > 0) {
            $payment->decrement('unallocated_cents', $fromUnallocated);
            $remaining -= $fromUnallocated;
        }

        $touchedDebts = [];

        $allocations = $payment->allocations()->where('amount_cents', '>', 0)->orderByDesc('id')->lockForUpdate()->get();

        foreach ($allocations as $allocation) {
            if ($remaining <= 0) {
                break;
            }

            $alreadyReversed = -1 * (int) PaymentAllocation::where('reverses_allocation_id', $allocation->getKey())->sum('amount_cents');
            $amount = min($remaining, $allocation->amount_cents - $alreadyReversed);
            if ($amount <= 0) {
                continue;
            }

            PaymentAllocation::create([
                'payment_transaction_id' => $refund->getKey(),
                'debt_id' => $allocation->debt_id,
                'agreement_installment_id' => $allocation->agreement_installment_id,
                'debt_installment_id' => $allocation->debt_installment_id,
                'reverses_allocation_id' => $allocation->getKey(),
                'amount_cents' => -$amount,
            ]);

            $target = $allocation->agreementInstallment ?? $allocation->debtInstallment;
            if ($target !== null) {
                $this->applyToTarget($target, -$amount);
            }

            $touchedDebts[$allocation->debt_id] = $target instanceof AgreementInstallment ? $target->agreement : null;
            $remaining -= $amount;
        }

        // Refund larger than what is left to reverse: keep it visible for finance instead of failing silently.
        if ($remaining > 0) {
            $refund->update(['unallocated_cents' => $remaining]);
        }

        foreach ($touchedDebts as $debtId => $agreement) {
            $this->reopenIfNoLongerPaid(Debt::findOrFail($debtId), $agreement);
        }
    }

    /** @return Collection<int, AgreementInstallment|DebtInstallment> */
    private function targets(Debt $debt, ?Agreement $agreement, ?AgreementInstallment $preferred): Collection
    {
        if ($agreement !== null) {
            $installments = $agreement->installments()
                ->whereIn('status', [AgreementInstallment::STATUS_OPEN, AgreementInstallment::STATUS_PARTIAL])
                ->lockForUpdate()
                ->get();

            return $preferred === null
                ? $installments
                : $installments->sortBy(fn (AgreementInstallment $i) => $i->is($preferred) ? -1 : $i->installment_number)->values();
        }

        return $debt->installments()
            ->whereIn('status', ['open', 'partial'])
            ->orderBy('due_date')
            ->orderBy('installment_number')
            ->lockForUpdate()
            ->get();
    }

    private function applyToTarget(AgreementInstallment|DebtInstallment $target, int $deltaCents): void
    {
        $paid = max(0, $target->paid_cents + $deltaCents);

        $target->update([
            'paid_cents' => $paid,
            'status' => match (true) {
                $paid >= $target->totalCents() => 'paid',
                $paid > 0 => 'partial',
                default => 'open',
            },
        ]);
    }

    private function settleIfFullyPaid(Debt $debt, ?Agreement $agreement): void
    {
        if ($agreement !== null) {
            if ($agreement->installments()->where('status', '!=', AgreementInstallment::STATUS_PAID)->exists()) {
                return;
            }

            $agreement->update(['status' => Agreement::STATUS_COMPLETED, 'closed_at' => now(), 'close_reason' => 'Todas as parcelas pagas.']);
        } elseif ($debt->installments()->exists()) {
            if ($debt->installments()->where('status', '!=', 'paid')->exists()) {
                return;
            }
        } elseif ($debt->paidAgainstTotalCents() < $debt->totalAmountCents()) {
            return;
        }

        if ($this->lifecycle->canTransition($debt, Debt::STATUS_SETTLED)) {
            $this->lifecycle->transition($debt, Debt::STATUS_SETTLED, reason: 'Quitada por pagamentos confirmados.');
        }
    }

    private function reopenIfNoLongerPaid(Debt $debt, ?Agreement $agreement): void
    {
        if ($agreement?->status === Agreement::STATUS_COMPLETED) {
            $agreement->update([
                'status' => $agreement->kind === Agreement::KIND_PROMISE ? Agreement::STATUS_APPROVED : Agreement::STATUS_SIGNED,
                'closed_at' => null,
                'close_reason' => null,
            ]);
        }

        if ($debt->status === Debt::STATUS_SETTLED) {
            $target = match ($agreement?->kind) {
                Agreement::KIND_AGREEMENT => Debt::STATUS_AGREED,
                Agreement::KIND_PROMISE => Debt::STATUS_NEGOTIATING,
                default => Debt::STATUS_ACTIVE_COLLECTION,
            };

            $this->lifecycle->reopenAfterReversal($debt, $target, 'Pagamento estornado.');
        }
    }

    private function isActive(Agreement $agreement): bool
    {
        return ($agreement->kind === Agreement::KIND_AGREEMENT && $agreement->status === Agreement::STATUS_SIGNED)
            || ($agreement->kind === Agreement::KIND_PROMISE && $agreement->status === Agreement::STATUS_APPROVED);
    }
}
