<?php

namespace App\Services;

use App\Models\Debt;
use App\Models\ExternalPaymentReport;
use App\Models\PaymentCharge;
use App\Models\PaymentTransaction;
use App\Models\ProviderWebhookEvent;
use App\Models\User;
use App\Payments\Data\ProviderEvent;
use App\Payments\PaymentProviderRegistry;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns verified provider events and finance-verified external reports into
 * transactions and allocations, exactly once.
 *
 * - Ingestion is idempotent on (provider, idempotency_key); a repeated
 *   webhook returns the stored event without reprocessing.
 * - Transactions are unique on (provider, provider_transaction_id), so two
 *   different events about the same payment cannot double-count it.
 * - Out of order: "settled" before "confirmed" creates the payment from the
 *   settled event; a later "confirmed" is a no-op. A refund for an unknown
 *   payment is deferred and retried when that payment arrives.
 */
class PaymentReconciliationService
{
    public const FINANCE_ROLES = ['super_admin', 'superadmin', 'manager', 'finance'];

    public function __construct(
        private readonly PaymentProviderRegistry $providers,
        private readonly PaymentAllocator $allocator,
    ) {}

    /**
     * Authenticate, store and process a raw webhook.
     *
     * @param  array<string, string>  $headers  lower-cased header names
     *
     * @throws AuthorizationException when the signature is invalid
     */
    public function ingest(string $providerKey, string $rawBody, array $headers): ProviderWebhookEvent
    {
        $provider = $this->providers->get($providerKey);

        if (! $provider->verifyWebhook($rawBody, $headers)) {
            throw new AuthorizationException('Assinatura de webhook inválida.');
        }

        $event = $provider->parseWebhook($rawBody);

        $existing = ProviderWebhookEvent::where('provider', $providerKey)->where('idempotency_key', $event->idempotencyKey)->first();
        if ($existing !== null) {
            return $existing; // duplicate delivery
        }

        try {
            $record = ProviderWebhookEvent::create([
                'provider' => $providerKey,
                'idempotency_key' => $event->idempotencyKey,
                'event_type' => $event->type,
                'provider_charge_id' => $event->providerChargeId,
                'provider_transaction_id' => $event->providerTransactionId,
                'payload' => json_decode($rawBody, true),
                'occurred_at' => $event->occurredAt,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Concurrent duplicate delivery won the insert race.
            return ProviderWebhookEvent::where('provider', $providerKey)
                ->where('idempotency_key', $event->idempotencyKey)
                ->firstOrFail();
        }

        $this->process($record);
        $record->refresh();

        // A new payment may unblock refunds that arrived before it.
        if ($record->processing_status === ProviderWebhookEvent::STATUS_PROCESSED && $event->providerChargeId) {
            ProviderWebhookEvent::where('provider', $providerKey)
                ->where('provider_charge_id', $event->providerChargeId)
                ->where('processing_status', ProviderWebhookEvent::STATUS_DEFERRED)
                ->orderBy('id')
                ->each(fn (ProviderWebhookEvent $deferred) => $this->process($deferred));
        }

        return $record->refresh();
    }

    /** Process (or reprocess) a stored event. Safe to call repeatedly. */
    public function process(ProviderWebhookEvent $record): void
    {
        try {
            DB::transaction(function () use ($record): void {
                $record = ProviderWebhookEvent::whereKey($record->getKey())->lockForUpdate()->firstOrFail();

                if (in_array($record->processing_status, [ProviderWebhookEvent::STATUS_PROCESSED, ProviderWebhookEvent::STATUS_UNMATCHED], true)) {
                    return;
                }

                $event = $this->providers->get($record->provider)->parseWebhook(json_encode($record->payload));
                $status = $this->handle($record->provider, $event);

                $record->update([
                    'processing_status' => $status,
                    'processing_error' => null,
                    'attempts' => $record->attempts + 1,
                    'processed_at' => $status === ProviderWebhookEvent::STATUS_PROCESSED ? now() : null,
                ]);
            });
        } catch (Throwable $e) {
            // Keep the event for review/retry; the money state was rolled back with the transaction.
            $record->update([
                'processing_status' => ProviderWebhookEvent::STATUS_FAILED,
                'processing_error' => $e->getMessage(),
                'attempts' => $record->attempts + 1,
            ]);
        }
    }

    public function reportExternalPayment(Debt $debt, int $amountCents, CarbonImmutable $paidOn, User $reporter, array $extra = []): ExternalPaymentReport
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

        return ExternalPaymentReport::create([
            'debt_id' => $debt->getKey(),
            'reported_by' => $reporter->getKey(),
            'reported_amount_cents' => $amountCents,
            'paid_on' => $paidOn->toDateString(),
            'payment_method' => $extra['payment_method'] ?? null,
            'evidence_path' => $extra['evidence_path'] ?? null,
            'evidence_original_name' => $extra['evidence_original_name'] ?? null,
            'status' => ExternalPaymentReport::STATUS_PENDING,
        ]);
    }

    /**
     * Finance confirms an external payment (e.g. checked against the school's
     * bank statement). Only then does it become a transaction. Commission on
     * it still needs manual attribution approval (Phase 8).
     */
    public function verifyExternalReport(ExternalPaymentReport $report, int $verifiedAmountCents, User $reviewer, ?string $notes = null): PaymentTransaction
    {
        $this->assertFinance($reviewer);

        if ($verifiedAmountCents <= 0) {
            throw new DomainException('Informe o valor verificado.');
        }

        return DB::transaction(function () use ($report, $verifiedAmountCents, $reviewer, $notes): PaymentTransaction {
            $report = ExternalPaymentReport::whereKey($report->getKey())->lockForUpdate()->firstOrFail();

            if ($report->status !== ExternalPaymentReport::STATUS_PENDING) {
                throw new DomainException('Este relato já foi analisado.');
            }

            $report->update([
                'status' => ExternalPaymentReport::STATUS_VERIFIED,
                'verified_amount_cents' => $verifiedAmountCents,
                'reviewed_by' => $reviewer->getKey(),
                'reviewed_at' => now(),
                'review_notes' => $notes,
            ]);

            // Money already sits in the school's account, so it is settled on arrival.
            $transaction = PaymentTransaction::create([
                'external_payment_report_id' => $report->getKey(),
                'source' => PaymentTransaction::SOURCE_EXTERNAL,
                'type' => PaymentTransaction::TYPE_PAYMENT,
                'amount_cents' => $verifiedAmountCents,
                'status' => PaymentTransaction::STATUS_SETTLED,
                'paid_at' => $report->paid_on,
                'settled_at' => $report->paid_on,
            ]);

            $allocated = $this->allocator->allocateToDebt($transaction, $report->debt, $verifiedAmountCents);
            $transaction->update(['unallocated_cents' => $verifiedAmountCents - $allocated]);

            AuditLogger::log(
                event: 'external_payment_verified',
                auditable: $report,
                newValues: ['verified_amount_cents' => $verifiedAmountCents, 'payment_transaction_id' => $transaction->getKey()],
                metadata: array_filter(['actor_id' => $reviewer->getKey(), 'notes' => $notes]),
            );

            return $transaction->refresh();
        });
    }

    public function rejectExternalReport(ExternalPaymentReport $report, User $reviewer, string $reason): ExternalPaymentReport
    {
        $this->assertFinance($reviewer);

        if ($report->status !== ExternalPaymentReport::STATUS_PENDING) {
            throw new DomainException('Este relato já foi analisado.');
        }

        $report->update([
            'status' => ExternalPaymentReport::STATUS_REJECTED,
            'reviewed_by' => $reviewer->getKey(),
            'reviewed_at' => now(),
            'review_notes' => $reason,
        ]);

        return $report;
    }

    /** @return string resulting ProviderWebhookEvent status */
    private function handle(string $provider, ProviderEvent $event): string
    {
        $charge = $event->providerChargeId
            ? PaymentCharge::where('provider', $provider)->where('provider_charge_id', $event->providerChargeId)->lockForUpdate()->first()
            : null;

        if ($charge === null) {
            return ProviderWebhookEvent::STATUS_UNMATCHED;
        }

        return match ($event->type) {
            ProviderEvent::PAYMENT_CONFIRMED => $this->confirmPayment($provider, $charge, $event, settled: false),
            ProviderEvent::PAYMENT_SETTLED => $this->confirmPayment($provider, $charge, $event, settled: true),
            ProviderEvent::PAYMENT_REFUNDED => $this->refund($provider, $charge, $event),
            ProviderEvent::CHARGE_CANCELLED, ProviderEvent::CHARGE_EXPIRED => $this->closeCharge($charge, $event->type),
        };
    }

    private function confirmPayment(string $provider, PaymentCharge $charge, ProviderEvent $event, bool $settled): string
    {
        if (blank($event->providerTransactionId) || $event->amountCents <= 0) {
            throw new DomainException('Evento de pagamento sem transação ou valor.');
        }

        $transaction = PaymentTransaction::where('provider', $provider)
            ->where('provider_transaction_id', $event->providerTransactionId)
            ->lockForUpdate()
            ->first();

        if ($transaction === null) {
            try {
                // Savepoint: if a concurrent event for the same payment wins the
                // insert, only this block rolls back (row locks cannot guard a
                // row that does not exist yet; the unique key is the backstop).
                $transaction = DB::transaction(function () use ($provider, $charge, $event): PaymentTransaction {
                    $transaction = PaymentTransaction::create([
                        'payment_charge_id' => $charge->getKey(),
                        'source' => PaymentTransaction::SOURCE_PLATFORM,
                        'type' => PaymentTransaction::TYPE_PAYMENT,
                        'provider' => $provider,
                        'provider_transaction_id' => $event->providerTransactionId,
                        'amount_cents' => $event->amountCents,
                        'fee_cents' => $event->feeCents,
                        'status' => PaymentTransaction::STATUS_CONFIRMED,
                        'paid_at' => $event->occurredAt ?? now(),
                    ]);

                    $this->allocateAcrossItems($transaction, $charge);

                    return $transaction;
                });
            } catch (UniqueConstraintViolationException) {
                // The other event already recorded and allocated this payment; continue with its row.
                $transaction = PaymentTransaction::where('provider', $provider)
                    ->where('provider_transaction_id', $event->providerTransactionId)
                    ->lockForUpdate()
                    ->firstOrFail();
            }
        }

        // Never downgrade: a late "confirmed" after "settled" changes nothing.
        if ($settled && $transaction->status !== PaymentTransaction::STATUS_SETTLED) {
            $transaction->update(['status' => PaymentTransaction::STATUS_SETTLED, 'settled_at' => $event->occurredAt ?? now()]);
        }

        $this->refreshChargeStatus($charge);

        return ProviderWebhookEvent::STATUS_PROCESSED;
    }

    private function refund(string $provider, PaymentCharge $charge, ProviderEvent $event): string
    {
        if (blank($event->providerTransactionId) || blank($event->parentProviderTransactionId) || $event->amountCents <= 0) {
            throw new DomainException('Evento de estorno incompleto.');
        }

        if (PaymentTransaction::where('provider', $provider)->where('provider_transaction_id', $event->providerTransactionId)->exists()) {
            return ProviderWebhookEvent::STATUS_PROCESSED;
        }

        $payment = PaymentTransaction::where('provider', $provider)
            ->where('provider_transaction_id', $event->parentProviderTransactionId)
            ->where('type', PaymentTransaction::TYPE_PAYMENT)
            ->lockForUpdate()
            ->first();

        if ($payment === null) {
            return ProviderWebhookEvent::STATUS_DEFERRED; // refund arrived before its payment
        }

        if ($event->amountCents > $payment->amount_cents - $payment->refundedCents()) {
            throw new DomainException('Estorno maior que o saldo não estornado do pagamento.');
        }

        try {
            // Savepoint, as in confirmPayment: a concurrent event for the same refund may insert it first.
            DB::transaction(function () use ($provider, $charge, $event, $payment): void {
                $refund = PaymentTransaction::create([
                    'payment_charge_id' => $charge->getKey(),
                    'parent_transaction_id' => $payment->getKey(),
                    'source' => PaymentTransaction::SOURCE_PLATFORM,
                    'type' => PaymentTransaction::TYPE_REFUND,
                    'provider' => $provider,
                    'provider_transaction_id' => $event->providerTransactionId,
                    'amount_cents' => $event->amountCents,
                    'status' => PaymentTransaction::STATUS_CONFIRMED,
                    'paid_at' => $event->occurredAt ?? now(),
                ]);

                $this->allocator->reverse($refund, $payment, $event->amountCents);
            });
        } catch (UniqueConstraintViolationException) {
            // Already recorded (and reversed) by the concurrent event.
        }

        $this->refreshChargeStatus($charge);

        return ProviderWebhookEvent::STATUS_PROCESSED;
    }

    private function closeCharge(PaymentCharge $charge, string $type): string
    {
        // Money already received wins over a later cancel/expire notice.
        if ($charge->status === PaymentCharge::STATUS_CREATED) {
            $charge->update(['status' => $type === ProviderEvent::CHARGE_CANCELLED ? PaymentCharge::STATUS_CANCELLED : PaymentCharge::STATUS_EXPIRED]);
        }

        return ProviderWebhookEvent::STATUS_PROCESSED;
    }

    /** Fill charge items in order, each up to its own amount; the rest stays unallocated. */
    private function allocateAcrossItems(PaymentTransaction $transaction, PaymentCharge $charge): void
    {
        $left = $transaction->amount_cents;

        foreach ($charge->items()->with(['debt', 'agreementInstallment.agreement'])->get() as $item) {
            if ($left <= 0) {
                break;
            }

            // Cap per item by what earlier payments of this same charge already covered.
            $alreadyCovered = (int) DB::table('payment_allocations')
                ->join('payment_transactions', 'payment_transactions.id', '=', 'payment_allocations.payment_transaction_id')
                ->where('payment_transactions.payment_charge_id', $charge->getKey())
                ->where('payment_allocations.debt_id', $item->debt_id)
                ->sum('payment_allocations.amount_cents');

            $cap = min($left, max(0, $item->amount_cents - $alreadyCovered));
            if ($cap > 0) {
                $left -= $this->allocator->allocateToDebt($transaction, $item->debt, $cap, $item->agreementInstallment);
            }
        }

        $transaction->update(['unallocated_cents' => $left]);
    }

    private function refreshChargeStatus(PaymentCharge $charge): void
    {
        $paid = (int) $charge->transactions()->where('type', PaymentTransaction::TYPE_PAYMENT)->sum('amount_cents');
        $refunded = (int) $charge->transactions()->where('type', PaymentTransaction::TYPE_REFUND)->sum('amount_cents');
        $net = $paid - $refunded;

        $status = match (true) {
            $net >= $charge->amount_cents => PaymentCharge::STATUS_PAID,
            $net > 0 => PaymentCharge::STATUS_PARTIALLY_PAID,
            $paid > 0 => PaymentCharge::STATUS_CREATED, // fully refunded: payable again
            default => $charge->status,
        };

        if ($status !== $charge->status) {
            $charge->update(['status' => $status]);
        }
    }

    private function assertFinance(User $reviewer): void
    {
        if ($reviewer->isSchoolScoped() || ! $reviewer->hasAnyRole(self::FINANCE_ROLES)) {
            throw new DomainException('Somente o financeiro pode analisar pagamentos externos.');
        }
    }
}
