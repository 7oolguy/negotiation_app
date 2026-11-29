<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\AgreementInstallment;
use App\Models\Debt;
use App\Models\PaymentCharge;
use App\Models\SchoolPaymentAccount;
use App\Models\User;
use App\Payments\Data\ChargeRequest;
use App\Payments\PaymentProviderRegistry;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Issues Pix/boleto charges at the PSP, payable to the school's verified
 * beneficiary account. Issuing is not payment: the charge stays "created"
 * until a verified provider event confirms money.
 */
class ChargeService
{
    public function __construct(private readonly PaymentProviderRegistry $providers) {}

    /**
     * @param  list<array{debt: Debt, amount_cents: int, agreement_installment?: ?AgreementInstallment}>  $items  allocation order for partial payments
     */
    public function issue(SchoolPaymentAccount $account, array $items, string $method, CarbonImmutable $dueDate, User $actor): PaymentCharge
    {
        if ($actor->isSchoolScoped()) {
            throw new DomainException('Usuários da escola não emitem cobranças.');
        }
        if (! in_array($method, [PaymentCharge::METHOD_PIX, PaymentCharge::METHOD_BOLETO], true)) {
            throw new DomainException('Meio de pagamento inválido.');
        }
        if (! $account->isVerified()) {
            throw new DomainException('A conta recebedora da escola ainda não foi verificada.');
        }
        if ($items === []) {
            throw new DomainException('Informe ao menos uma dívida para a cobrança.');
        }
        if ($dueDate->lt(CarbonImmutable::today())) {
            throw new DomainException('O vencimento não pode estar no passado.');
        }

        $guardianId = null;
        $total = 0;

        foreach ($items as $item) {
            $debt = $item['debt'];
            $amount = (int) $item['amount_cents'];
            $installment = $item['agreement_installment'] ?? null;

            $guardianId ??= $debt->guardian_id;
            if ((int) $debt->guardian_id !== (int) $guardianId) {
                throw new DomainException('Todas as dívidas de uma cobrança devem ter o mesmo responsável financeiro.');
            }
            if (! $account->coversSchool($debt->school)) {
                throw new DomainException('A conta recebedora não pertence à escola desta dívida.');
            }
            if ($debt->isCollectionPaused()) {
                throw new DomainException("Dívida #{$debt->id} com cobrança pausada; não é possível emitir cobrança.");
            }
            if (in_array($debt->status, [Debt::STATUS_SETTLED, Debt::STATUS_WRITTEN_OFF], true)) {
                throw new DomainException("Dívida #{$debt->id} já encerrada.");
            }
            if ($amount <= 0) {
                throw new DomainException('O valor de cada item deve ser positivo.');
            }
            if ($installment !== null) {
                $this->assertChargeableInstallment($debt, $installment, $amount);
            }

            $total += $amount;
        }

        $provider = $this->providers->get($account->provider);
        $reference = (string) Str::uuid();
        $guardian = $items[0]['debt']->guardian;

        // Call the PSP before writing: if it fails, nothing is persisted.
        $result = $provider->createCharge(new ChargeRequest(
            method: $method,
            amountCents: $total,
            dueDate: $dueDate,
            beneficiaryAccountRef: $account->provider_account_ref,
            payerName: $guardian->name,
            payerDocument: $guardian->document,
            reference: $reference,
        ));

        return DB::transaction(function () use ($account, $items, $method, $dueDate, $actor, $provider, $result, $total, $guardianId): PaymentCharge {
            $charge = PaymentCharge::create([
                'school_payment_account_id' => $account->getKey(),
                'guardian_id' => $guardianId,
                'provider' => $provider->key(),
                'provider_charge_id' => $result->providerChargeId,
                'method' => $method,
                'amount_cents' => $total,
                'due_date' => $dueDate->toDateString(),
                'status' => PaymentCharge::STATUS_CREATED,
                'public_token' => Str::random(48),
                'pix_copy_paste' => $result->pixCopyPaste,
                'boleto_digitable_line' => $result->boletoDigitableLine,
                'boleto_url' => $result->boletoUrl,
                'expires_at' => $result->expiresAt,
                'created_by' => $actor->getKey(),
            ]);

            foreach (array_values($items) as $position => $item) {
                $charge->items()->create([
                    'debt_id' => $item['debt']->getKey(),
                    'agreement_installment_id' => ($item['agreement_installment'] ?? null)?->getKey(),
                    'position' => $position,
                    'amount_cents' => (int) $item['amount_cents'],
                ]);
            }

            AuditLogger::log(
                event: 'payment_charge_issued',
                auditable: $charge,
                newValues: $charge->only(['provider', 'provider_charge_id', 'method', 'amount_cents', 'due_date']),
                metadata: ['actor_id' => $actor->getKey()],
            );

            return $charge->load('items');
        });
    }

    private function assertChargeableInstallment(Debt $debt, AgreementInstallment $installment, int $amount): void
    {
        $agreement = $installment->agreement;
        $active = ($agreement->kind === Agreement::KIND_AGREEMENT && $agreement->status === Agreement::STATUS_SIGNED)
            || ($agreement->kind === Agreement::KIND_PROMISE && $agreement->status === Agreement::STATUS_APPROVED);

        if ((int) $agreement->debt_id !== (int) $debt->getKey() || ! $active) {
            throw new DomainException('A parcela informada não pertence a um acordo vigente desta dívida.');
        }
        if ($amount > $installment->remainingCents()) {
            throw new DomainException('O valor excede o saldo da parcela do acordo.');
        }
    }
}
