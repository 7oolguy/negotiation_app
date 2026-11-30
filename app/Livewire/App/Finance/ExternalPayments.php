<?php

namespace App\Livewire\App\Finance;

use App\Livewire\App\Finance\Concerns\OperatesAsFinance;
use App\Models\ExternalPaymentReport;
use App\Services\PaymentReconciliationService;
use App\Support\MoneyInput;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Pagamentos diretos: payments reported as made straight to the school.
 * Verifying (after checking the school's bank statement) creates the
 * transaction; its commission still goes through the attribution queue.
 * Rules live in PaymentReconciliationService.
 */
#[Layout('components.layouts.app')]
#[Title('Pagamentos diretos')]
class ExternalPayments extends Component
{
    use OperatesAsFinance, WithPagination;

    public const STATUSES = [
        ExternalPaymentReport::STATUS_PENDING => 'Pendente',
        ExternalPaymentReport::STATUS_VERIFIED => 'Verificado',
        ExternalPaymentReport::STATUS_REJECTED => 'Reprovado',
    ];

    /** Defaults to the pending queue; '' shows every report. */
    #[Url]
    public string $status = ExternalPaymentReport::STATUS_PENDING;

    /** Verified amount in reais. */
    public string $amount = '';

    /** How it was checked (verify) or rejection reason. */
    public string $notes = '';

    public function boot(): void
    {
        Gate::authorize('viewAny', ExternalPaymentReport::class);
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
        $this->form = null;
    }

    protected function prefill(): void
    {
        $this->reset('amount', 'notes');

        if (str_starts_with((string) $this->form, 'verify:')) {
            $this->amount = self::reais($this->report($this->formId())->reported_amount_cents);
        }
    }

    public function verify(int $id, PaymentReconciliationService $payments): void
    {
        $report = $this->report($id);
        $this->validate(['amount' => ['required', 'string'], 'notes' => ['required', 'string', 'max:5000']],
            [], ['amount' => 'valor conferido', 'notes' => 'como foi conferido']);

        $cents = MoneyInput::toCents($this->amount);
        if (! $cents) {
            $this->addError('amount', 'Informe um valor válido, ex.: 250,00.');

            return;
        }

        $this->attempt(fn () => $payments->verifyExternalReport($report, $cents, $this->user(), $this->notes), 'Pagamento externo verificado.');
    }

    public function reject(int $id, PaymentReconciliationService $payments): void
    {
        $report = $this->report($id);
        $this->validate(['notes' => ['required', 'string', 'max:5000']], [], ['notes' => 'motivo']);

        $this->attempt(fn () => $payments->rejectExternalReport($report, $this->user(), $this->notes), 'Relato reprovado.');
    }

    private function report(int $id): ExternalPaymentReport
    {
        return ExternalPaymentReport::findOrFail($id);
    }

    public function render(): View
    {
        return view('livewire.app.finance.external-payments', [
            'reports' => ExternalPaymentReport::query()
                ->with(['debt.school', 'debt.student'])
                ->when(array_key_exists($this->status, self::STATUSES), fn (Builder $q) => $q->where('status', $this->status))
                ->latest()
                ->paginate(25),
        ]);
    }
}
