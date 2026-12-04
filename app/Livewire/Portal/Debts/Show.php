<?php

namespace App\Livewire\Portal\Debts;

use App\Models\Debt;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Support\MoneyInput;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * One debt as the school sees it: summary, agreements, confirmed payments and
 * the public timeline (never internal notes). The only write: reporting a
 * payment received by the school; finance checks it before it counts.
 */
#[Layout('components.layouts.portal')]
class Show extends Component
{
    use WithFileUploads;

    public Debt $debt;

    public bool $reporting = false;

    public string $amount = '';

    public string $paidOn = '';

    public string $method = '';

    /** @var TemporaryUploadedFile|null */
    public $evidence = null;

    public function mount(Debt $debt): void
    {
        // 404, not 403: a school must not learn that another school's id exists.
        abort_unless(auth()->user()->canAccessSchoolId((int) $debt->school_id), 404);
        $this->debt = $debt;
        $this->paidOn = today()->toDateString();
    }

    public function report(PaymentService $payments): void
    {
        // Livewire state is client-controlled: re-check access on every action.
        abort_unless(auth()->user()->canAccessSchoolId((int) $this->debt->school_id), 404);

        $this->validate([
            'amount' => ['required', 'string'],
            'paidOn' => ['required', 'date', 'before_or_equal:today'],
            'method' => ['nullable', 'in:'.implode(',', array_keys(Payment::METHODS))],
            'evidence' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ], [], ['amount' => 'valor', 'paidOn' => 'data do pagamento', 'method' => 'forma', 'evidence' => 'comprovante']);

        $cents = MoneyInput::toCents($this->amount);
        if (! $cents) {
            $this->addError('amount', 'Informe um valor válido, ex.: 1.250,00.');

            return;
        }

        try {
            $payments->record($this->debt, $cents, CarbonImmutable::parse($this->paidOn), Payment::RECEIVED_BY_SCHOOL, auth()->user(), array_filter([
                'method' => $this->method ?: null,
                'evidence_path' => $this->evidence?->store('payment-evidence', 'private'),
                'evidence_original_name' => $this->evidence?->getClientOriginalName(),
            ]));
        } catch (DomainException $e) {
            $this->addError('amount', $e->getMessage());

            return;
        }

        $this->reset('reporting', 'amount', 'method', 'evidence');
        session()->flash('status', 'Pagamento informado. O escritório vai conferir antes de dar baixa.');
    }

    public function render(): View
    {
        $this->debt->load(['school', 'student', 'guardian', 'agreements.installments', 'publicCollectionActions']);

        return view('livewire.portal.debts.show', [
            'pendingReports' => $this->debt->payments()->where('status', Payment::STATUS_REPORTED)->latest()->get(),
            // Only checked money is shown as received; refunded payments stay listed for transparency.
            'payments' => $this->debt->payments()->whereIn('status', [Payment::STATUS_CONFIRMED, Payment::STATUS_REFUNDED])->latest('paid_on')->get(),
        ])->title($this->debt->student?->name ?? 'Dívida');
    }
}
