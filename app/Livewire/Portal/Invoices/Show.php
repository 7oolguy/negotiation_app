<?php

namespace App\Livewire\Portal\Invoices;

use App\Models\CommissionEntry;
use App\Models\CommissionInvoice;
use App\Services\AttributionService;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Invoice lines; the school can contest a commission, which finance then resolves. */
#[Layout('components.layouts.portal')]
class Show extends Component
{
    public CommissionInvoice $invoice;

    /** Line being contested (entry id) and the reason typed for it. */
    public ?int $contesting = null;

    public string $reason = '';

    public function mount(CommissionInvoice $invoice): void
    {
        abort_unless(auth()->user()->canAccessSchoolId((int) $invoice->school_id), 404);
        $this->invoice = $invoice;
    }

    public function contest(AttributionService $attribution): void
    {
        $this->validate(['reason' => ['required', 'string', 'min:5']], [], ['reason' => 'motivo']);

        // The entry must belong to this invoice (ids come from the browser); the service re-checks school access.
        $entry = CommissionEntry::whereKey($this->contesting)
            ->whereHas('invoiceLine', fn ($q) => $q->where('commission_invoice_id', $this->invoice->id))
            ->first();
        abort_unless($entry !== null, 404);

        try {
            $attribution->openDispute($entry, $this->reason, auth()->user());
        } catch (DomainException $e) {
            $this->addError('reason', $e->getMessage());

            return;
        }

        $this->reset('contesting', 'reason');
        session()->flash('status', 'Contestação enviada. O escritório vai analisar.');
    }

    public function render(): View
    {
        $this->invoice->load(['school', 'lines.entry.debt.student', 'lines.entry.disputes']);

        return view('livewire.portal.invoices.show')->title('Fatura '.$this->invoice->period_start->format('m/Y'));
    }
}
