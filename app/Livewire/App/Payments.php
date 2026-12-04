<?php

namespace App\Livewire\App;

use App\Livewire\App\Finance\Concerns\OperatesAsFinance;
use App\Models\Payment;
use App\Services\PaymentService;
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
 * Pagamentos: every recorded payment, defaulting to the ones waiting to be
 * checked. Finance confirms (money counts), rejects or refunds here.
 * Rules live in PaymentService.
 */
#[Layout('components.layouts.app')]
#[Title('Pagamentos')]
class Payments extends Component
{
    use OperatesAsFinance, WithPagination;

    /** Defaults to the queue to check; '' shows every payment. */
    #[Url]
    public string $status = Payment::STATUS_REPORTED;

    /** Confirmed amount in reais. */
    public string $amount = '';

    /** How it was checked, rejection reason or refund reason. */
    public string $notes = '';

    public function boot(): void
    {
        Gate::authorize('viewAny', Payment::class);
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
        $this->form = null;
    }

    protected function prefill(): void
    {
        $this->reset('amount', 'notes');

        if (str_starts_with((string) $this->form, 'confirm:')) {
            $this->amount = self::reais(Payment::findOrFail($this->formId())->amount_cents);
        }
    }

    public function confirm(int $id, PaymentService $payments): void
    {
        $this->validate(['amount' => ['required', 'string'], 'notes' => ['required', 'string', 'max:5000']],
            [], ['amount' => 'valor conferido', 'notes' => 'como foi conferido']);

        $cents = MoneyInput::toCents($this->amount);
        if (! $cents) {
            $this->addError('amount', 'Informe um valor válido, ex.: 250,00.');

            return;
        }

        $this->attempt(fn () => $payments->confirm(Payment::findOrFail($id), $cents, $this->user(), $this->notes), 'Pagamento confirmado.');
    }

    public function reject(int $id, PaymentService $payments): void
    {
        $this->validate(['notes' => ['required', 'string', 'max:5000']], [], ['notes' => 'motivo']);

        $this->attempt(fn () => $payments->reject(Payment::findOrFail($id), $this->user(), $this->notes), 'Pagamento recusado.');
    }

    public function refund(int $id, PaymentService $payments): void
    {
        $this->validate(['notes' => ['required', 'string', 'max:5000']], [], ['notes' => 'motivo do estorno']);

        $this->attempt(fn () => $payments->refund(Payment::findOrFail($id), $this->user(), $this->notes), 'Pagamento estornado.');
    }

    public function render(): View
    {
        return view('livewire.app.payments', [
            'payments' => Payment::query()
                ->with(['debt.school', 'debt.student', 'reporter'])
                ->when(array_key_exists($this->status, Payment::STATUSES), fn (Builder $q) => $q->where('status', $this->status))
                ->latest()
                ->paginate(25),
        ]);
    }
}
