<?php

namespace App\Livewire\App\Debts\Tabs;

use App\Livewire\App\Debts\Concerns\OperatesOnDebt;
use App\Models\AgreementInstallment;
use App\Models\PaymentCharge;
use App\Models\SchoolPaymentAccount;
use App\Services\ChargeService;
use App\Support\MoneyInput;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Pix/boleto charges of a debt: issue one (only to verified accounts covering
 * the debt's school) and share the payer link. ChargeService holds the rules.
 */
class Charges extends Component
{
    use OperatesOnDebt;

    public bool $issuing = false;

    public string $accountId = '';

    public string $method = PaymentCharge::METHOD_PIX;

    public string $installmentId = '';

    public string $amount = '';

    public string $dueDate = '';

    public function startIssue(): void
    {
        $this->issuing = true;
        $this->flash = null;
        $this->resetValidation();
        $this->accountId = (string) (array_key_first($this->accountOptions()) ?? '');
        $this->dueDate = today()->addDays(3)->toDateString();
        $this->amount = $this->centsToInput($this->defaultAmount());
    }

    /** Choosing an agreement installment pre-fills its open balance. */
    public function updatedInstallmentId(): void
    {
        $installment = $this->installmentId !== '' ? $this->openInstallments()->firstWhere('id', (int) $this->installmentId) : null;
        $this->amount = $this->centsToInput($installment?->remainingCents() ?? $this->defaultAmount());
    }

    public function issue(ChargeService $charges): void
    {
        $this->validate([
            'accountId' => ['required', 'in:'.implode(',', array_keys($this->accountOptions()))],
            'method' => ['required', 'in:'.PaymentCharge::METHOD_PIX.','.PaymentCharge::METHOD_BOLETO],
            'installmentId' => ['nullable', 'in:'.$this->openInstallments()->pluck('id')->implode(',')],
            'dueDate' => ['required', 'date', 'after_or_equal:today'],
        ], [], ['accountId' => 'conta recebedora', 'dueDate' => 'vencimento', 'installmentId' => 'parcela']);

        $cents = MoneyInput::toCents($this->amount);
        if (! $cents) {
            $this->addError('amount', 'Informe um valor válido, ex.: 250,00.');

            return;
        }

        $this->attempt(fn () => $charges->issue(
            SchoolPaymentAccount::findOrFail((int) $this->accountId),
            [['debt' => $this->debt, 'amount_cents' => $cents, 'agreement_installment' => $this->installmentId !== '' ? AgreementInstallment::findOrFail((int) $this->installmentId) : null]],
            $this->method,
            CarbonImmutable::parse($this->dueDate),
            $this->user(),
        ), 'Cobrança emitida. Envie o link do pagador somente ao responsável financeiro.', ['issuing', 'installmentId', 'amount']);
    }

    /** @return array<int, string> verified accounts that may receive for this debt's school */
    public function accountOptions(): array
    {
        return SchoolPaymentAccount::query()
            ->where('verification_status', SchoolPaymentAccount::STATUS_VERIFIED)
            ->get()
            ->filter(fn (SchoolPaymentAccount $a): bool => $a->coversSchool($this->debt->school))
            ->mapWithKeys(fn (SchoolPaymentAccount $a): array => [$a->id => "{$a->beneficiary_name} ({$a->provider})"])
            ->all();
    }

    private function openInstallments()
    {
        return $this->debt->activeAgreement()?->installments->filter(fn (AgreementInstallment $i): bool => $i->remainingCents() > 0)->values() ?? collect();
    }

    private function defaultAmount(): int
    {
        $agreement = $this->debt->activeAgreement();

        return $agreement
            ? (int) $agreement->installments->sum(fn (AgreementInstallment $i) => $i->remainingCents())
            : $this->debt->remainingCents();
    }

    private function centsToInput(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.');
    }

    public function render(): View
    {
        return view('livewire.app.debts.tabs.charges', [
            'charges' => $this->debt->paymentCharges()->latest('payment_charges.created_at')->get(),
            'installmentOptions' => $this->issuing ? $this->openInstallments()->mapWithKeys(fn (AgreementInstallment $i): array => [$i->id => sprintf(
                '%s · venc. %s · saldo %s',
                $i->isEntry() ? 'Entrada' : "Parcela {$i->installment_number}",
                $i->due_date->format('d/m/Y'),
                number_format($i->remainingCents() / 100, 2, ',', '.'),
            )])->all() : [],
        ]);
    }
}
