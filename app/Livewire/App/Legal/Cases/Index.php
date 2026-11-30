<?php

namespace App\Livewire\App\Legal\Cases;

use App\Models\JudicialCase;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Judicial cases list (legal team only); cases are opened from the debt's Judicial tab. */
#[Layout('components.layouts.app')]
#[Title('Casos judiciais')]
class Index extends Component
{
    use WithPagination;

    #[Url(as: 'etapa')]
    public string $stage = '';

    #[Url(as: 'busca')]
    public string $search = '';

    public function boot(): void
    {
        Gate::authorize('viewAny', JudicialCase::class);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $term = trim($this->search);

        return view('livewire.app.legal.cases.index', [
            'cases' => JudicialCase::query()
                ->with(['debt.school', 'debt.guardian'])
                ->when(array_key_exists($this->stage, JudicialCase::STAGES), fn (Builder $q) => $q->where('stage', $this->stage))
                ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                    ->where('case_number', 'like', "%{$term}%")
                    ->orWhereHas('debt.guardian', fn (Builder $g) => $g->where('name', 'like', "%{$term}%"))))
                ->latest()
                ->paginate(20),
        ]);
    }
}
