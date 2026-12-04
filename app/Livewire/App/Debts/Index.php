<?php

namespace App\Livewire\App\Debts;

use App\Models\CollectionTask;
use App\Models\Debt;
use App\Models\School;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Casos: the one list of cases, with saved views (my portfolio, without a
 * responsible, suspended, everything) and filters by stage, situation and
 * school. Replaces the collector desk, the old debt list and the judicial
 * cases list. Create/import stay in the admin.
 */
#[Layout('components.layouts.app')]
#[Title('Casos')]
class Index extends Component
{
    use WithPagination;

    public const VIEWS = [
        'minha' => 'Minha carteira',
        'sem-responsavel' => 'Sem responsável',
        'suspensos' => 'Suspensos',
        'todos' => 'Todos',
    ];

    /** Saved view; '' picks the default for the user (collectors: their portfolio). */
    #[Url(as: 'visao')]
    public string $view = '';

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'etapa')]
    public string $stage = '';

    #[Url(as: 'situacao')]
    public string $situation = '';

    #[Url(as: 'escola')]
    public string $schoolId = '';

    public function boot(): void
    {
        Gate::authorize('viewAny', Debt::class);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function currentView(): string
    {
        return array_key_exists($this->view, self::VIEWS) ? $this->view : ($this->user()->isCollectorOnly() ? 'minha' : 'todos');
    }

    private function user(): User
    {
        return auth()->user();
    }

    public function render(): View
    {
        $term = trim($this->search);
        $digits = preg_replace('/\D/', '', $term);

        $cases = Debt::query()
            ->forUser($this->user())
            ->with(['school', 'student', 'guardian', 'activeAssignment.collector', 'agreements'])
            ->withCount(['collectionTasks as pending_tasks_count' => fn (Builder $q) => $q->where('status', CollectionTask::STATUS_PENDING)])
            ->when($this->currentView() === 'minha', fn (Builder $q) => $q->assignedTo($this->user())->unfinished())
            ->when($this->currentView() === 'sem-responsavel', fn (Builder $q) => $q->whereDoesntHave('activeAssignment')->unfinished())
            ->when($this->currentView() === 'suspensos', fn (Builder $q) => $q->where('situation', Debt::SITUATION_SUSPENDED))
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('external_reference', 'like', "%{$term}%")
                ->orWhereHas('student', fn (Builder $s) => $s->where('name', 'like', "%{$term}%"))
                ->orWhereHas('guardian', fn (Builder $g) => $g->where('name', 'like', "%{$term}%")
                    ->when($digits !== '', fn (Builder $g) => $g->orWhere('document', 'like', "%{$digits}%")))
                ->orWhereHas('judicialCases', fn (Builder $c) => $c->where('case_number', 'like', "%{$term}%"))))
            // Only known values reach the query (they come from the URL).
            ->when(array_key_exists($this->stage, Debt::STAGES), fn (Builder $q) => $q->where('stage', $this->stage))
            ->when(array_key_exists($this->situation, Debt::SITUATIONS), fn (Builder $q) => $q->where('situation', $this->situation))
            ->when(ctype_digit($this->schoolId), fn (Builder $q) => $q->where('school_id', (int) $this->schoolId))
            ->latest()
            ->paginate(25);

        return view('livewire.app.debts.index', [
            'cases' => $cases,
            'schools' => School::orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }
}
