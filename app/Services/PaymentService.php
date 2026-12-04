<?php

namespace App\Services;

use App\Models\Debt;
use App\Models\Payment;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Payments as the flowchart describes them (module 6): receive the
 * information, record it, check it, then confirm and update the balance.
 *
 * - Anyone who can see the debt may record a payment (school users only
 *   as "paid at the school"); it stays "reported" until checked. The money
 *   is always the school's: the office never holds it.
 * - Only finance confirms, rejects or refunds. Confirming spreads the money
 *   over installments (PaymentAllocator) and may settle the debt.
 * - A refund needs a reason and reverses the whole payment.
 */
class PaymentService
{
    public const FINANCE_ROLES = ['super_admin', 'superadmin', 'manager', 'finance'];

    public function __construct(private readonly PaymentAllocator $allocator) {}

    public static function isFinance(User $user): bool
    {
        return ! $user->isSchoolScoped() && $user->hasAnyRole(self::FINANCE_ROLES);
    }

    /**
     * @param  array{method?: ?string, evidence_path?: ?string, evidence_original_name?: ?string, notes?: ?string}  $extra
     */
    public function record(Debt $debt, int $amountCents, CarbonImmutable $paidOn, string $paidVia, User $reporter, array $extra = []): Payment
    {
        if (! $reporter->canAccessSchoolId((int) $debt->school_id)) {
            throw new DomainException('Sem acesso a esta dívida.');
        }
        if ($amountCents <= 0) {
            throw new DomainException('Informe um valor positivo.');
        }
        if ($paidOn->isFuture()) {
            throw new DomainException('A data do pagamento não pode estar no futuro.');
        }
        if (! array_key_exists($paidVia, Payment::CHANNELS)) {
            throw new DomainException('Informe como o pagamento foi feito.');
        }
        // A school reports what was paid at its own counter or account.
        if ($reporter->isSchoolScoped() && $paidVia !== Payment::VIA_SCHOOL) {
            throw new DomainException('A escola só pode informar pagamentos feitos direto na escola.');
        }

        return Payment::create([
            'debt_id' => $debt->getKey(),
            'amount_cents' => $amountCents,
            'paid_on' => $paidOn->toDateString(),
            'method' => $extra['method'] ?? null,
            'paid_via' => $paidVia,
            'status' => Payment::STATUS_REPORTED,
            'evidence_path' => $extra['evidence_path'] ?? null,
            'evidence_original_name' => $extra['evidence_original_name'] ?? null,
            'notes' => $extra['notes'] ?? null,
            'reported_by' => $reporter->getKey(),
        ]);
    }

    /**
     * Confirm after checking the money arrived (bank statement, school
     * confirmation). The checked amount may differ from the reported one.
     */
    public function confirm(Payment $payment, int $confirmedCents, User $reviewer, string $notes): Payment
    {
        $this->assertFinance($reviewer);

        if ($confirmedCents <= 0) {
            throw new DomainException('Informe o valor conferido.');
        }

        return DB::transaction(function () use ($payment, $confirmedCents, $reviewer, $notes): Payment {
            $payment = $this->claim($payment, Payment::STATUS_REPORTED, [
                'status' => Payment::STATUS_CONFIRMED,
                'amount_cents' => $confirmedCents,
                // The fee rate (administrative or judicial) follows the stage the case was in when the money came.
                'case_stage' => $payment->debt->stage,
                'reviewed_by' => $reviewer->getKey(),
                'reviewed_at' => now(),
                'review_notes' => $notes,
            ]);

            $allocated = $this->allocator->allocateToDebt($payment, $payment->debt, $confirmedCents);
            $payment->update(['unallocated_cents' => $confirmedCents - $allocated]);

            AuditLogger::log(event: 'payment_confirmed', auditable: $payment,
                newValues: ['amount_cents' => $confirmedCents, 'allocated_cents' => $allocated],
                metadata: ['actor_id' => $reviewer->getKey()]);

            return $payment->refresh();
        });
    }

    public function reject(Payment $payment, User $reviewer, string $reason): Payment
    {
        $this->assertFinance($reviewer);

        return DB::transaction(function () use ($payment, $reviewer, $reason): Payment {
            $payment = $this->claim($payment, Payment::STATUS_REPORTED, [
                'status' => Payment::STATUS_REJECTED,
                'reviewed_by' => $reviewer->getKey(),
                'reviewed_at' => now(),
                'review_notes' => $reason,
            ]);

            AuditLogger::log(event: 'payment_rejected', auditable: $payment, metadata: ['actor_id' => $reviewer->getKey(), 'reason' => $reason]);

            return $payment;
        });
    }

    /** Authorized refund of a confirmed payment: its allocations are reversed and the debt reopens if needed. */
    public function refund(Payment $payment, User $reviewer, string $reason): Payment
    {
        $this->assertFinance($reviewer);

        if (blank($reason)) {
            throw new DomainException('Informe o motivo do estorno.');
        }

        return DB::transaction(function () use ($payment, $reviewer, $reason): Payment {
            $payment = $this->claim($payment, Payment::STATUS_CONFIRMED, [
                'status' => Payment::STATUS_REFUNDED,
                'refunded_by' => $reviewer->getKey(),
                'refunded_at' => now(),
                'refund_reason' => $reason,
            ], 'Só pagamentos confirmados podem ser estornados.');

            $this->allocator->reverse($payment);

            AuditLogger::log(event: 'payment_refunded', auditable: $payment, metadata: ['actor_id' => $reviewer->getKey(), 'reason' => $reason]);

            return $payment;
        });
    }

    /**
     * Move the payment out of $from in one conditional UPDATE. Only one of two
     * concurrent reviewers can match the old status, on any database, so a
     * payment is never confirmed (and allocated) or refunded twice.
     *
     * @param  array<string, mixed>  $changes
     */
    private function claim(Payment $payment, string $from, array $changes, string $refusal = 'Este pagamento já foi conferido.'): Payment
    {
        $claimed = Payment::whereKey($payment->getKey())->where('status', $from)->update($changes + ['updated_at' => now()]);

        if ($claimed !== 1) {
            throw new DomainException($refusal);
        }

        return Payment::findOrFail($payment->getKey());
    }

    private function assertFinance(User $reviewer): void
    {
        if (! self::isFinance($reviewer)) {
            throw new DomainException('Somente o financeiro pode conferir pagamentos.');
        }
    }
}
