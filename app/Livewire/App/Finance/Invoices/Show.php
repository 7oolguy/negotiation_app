<?php

namespace App\Livewire\App\Finance\Invoices;

use App\Models\CommissionInvoice;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Read-only invoice with its lines; disputes are handled in the ledger. */
#[Layout('components.layouts.app')]
class Show extends Component
{
    public CommissionInvoice $invoice;

    public function boot(): void
    {
        // viewAny, not view: the invoice policy also lets school users see their own
        // invoices (portal), but this staff screen is finance-only like the Filament one.
        Gate::authorize('viewAny', CommissionInvoice::class);
    }

    public function render(): View
    {
        $this->invoice->load(['school', 'lines.entry.debt.student']);

        return view('livewire.app.finance.invoices.show')->title('Fatura '.$this->invoice->period_start->format('m/Y').' · '.$this->invoice->school?->name);
    }
}
