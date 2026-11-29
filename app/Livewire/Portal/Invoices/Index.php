<?php

namespace App\Livewire\Portal\Invoices;

use App\Models\CommissionInvoice;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/** Monthly commission invoices of the user's schools. */
#[Layout('components.layouts.portal')]
#[Title('Faturas de comissão')]
class Index extends Component
{
    use WithPagination;

    public function render(): View
    {
        return view('livewire.portal.invoices.index', [
            'invoices' => CommissionInvoice::query()
                ->whereIn('school_id', auth()->user()->schools()->select('schools.id'))
                ->with('school')->withCount('lines')
                ->orderByDesc('period_start')
                ->paginate(20),
        ]);
    }
}
