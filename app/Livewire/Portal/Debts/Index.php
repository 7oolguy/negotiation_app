<?php

namespace App\Livewire\Portal\Debts;

use App\Models\Debt;
use App\Support\DebtPresenter;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** School's debts: read-only list, always scoped to the user's schools. */
#[Layout('components.layouts.portal')]
#[Title('Dívidas')]
class Index extends Component
{
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public string $status = '';

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $debts = Debt::query()
            ->forUser(auth()->user())
            ->with(['school', 'student', 'guardian', 'agreements'])
            ->withSum('paymentAllocations as recovered_cents', 'amount_cents')
            ->when($this->search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('external_reference', 'like', "%{$this->search}%")
                ->orWhereHas('student', fn (Builder $s) => $s->where('name', 'like', "%{$this->search}%"))
                ->orWhereHas('guardian', fn (Builder $g) => $g->where('name', 'like', "%{$this->search}%"))))
            // Only known statuses reach the query (the value comes from the URL).
            ->when(array_key_exists($this->status, DebtPresenter::PORTAL_LABELS), fn (Builder $q) => $q->portalStatus($this->status))
            ->latest()
            ->paginate(20);

        return view('livewire.portal.debts.index', ['debts' => $debts]);
    }
}
