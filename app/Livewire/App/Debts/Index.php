<?php

namespace App\Livewire\App\Debts;

use App\Models\Debt;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** All debts for the operations team (e.g. to find unassigned cases). Create/import stay in the admin. */
#[Layout('components.layouts.app')]
#[Title('Dívidas')]
class Index extends Component
{
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'etapa')]
    public string $stage = '';

    #[Url(as: 'situacao')]
    public string $situation = '';

    /** '' all | 'sim' with a responsible collector | 'nao' without. */
    #[Url(as: 'responsavel')]
    public string $assigned = '';

    public function boot(): void
    {
        Gate::authorize('viewAny', Debt::class);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $debts = Debt::query()
            ->forUser(auth()->user())
            ->with(['school', 'student', 'guardian', 'activeAssignment.collector', 'agreements'])
            ->when($this->search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('external_reference', 'like', "%{$this->search}%")
                ->orWhereHas('student', fn (Builder $s) => $s->where('name', 'like', "%{$this->search}%"))
                ->orWhereHas('guardian', fn (Builder $g) => $g->where('name', 'like', "%{$this->search}%")->orWhere('document', 'like', '%'.preg_replace('/\D/', '', $this->search).'%'))))
            ->when(array_key_exists($this->stage, Debt::STAGES), fn (Builder $q) => $q->where('stage', $this->stage))
            ->when(array_key_exists($this->situation, Debt::SITUATIONS), fn (Builder $q) => $q->where('situation', $this->situation))
            ->when($this->assigned === 'sim', fn (Builder $q) => $q->whereHas('activeAssignment'))
            ->when($this->assigned === 'nao', fn (Builder $q) => $q->whereDoesntHave('activeAssignment'))
            ->latest()
            ->paginate(25);

        return view('livewire.app.debts.index', ['debts' => $debts]);
    }
}
