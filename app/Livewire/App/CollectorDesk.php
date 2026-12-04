<?php

namespace App\Livewire\App;

use App\Models\CollectionTask;
use App\Models\Debt;
use App\Models\User;
use App\Services\DebtLifecycleService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Mesa do Cobrador: tasks due today (and overdue) plus the assigned portfolio.
 * Collectors see only their own cases; managers see every active assignment.
 * Access: the use-collector-desk gate (AppServiceProvider).
 */
#[Layout('components.layouts.app')]
#[Title('Mesa do Cobrador')]
class CollectorDesk extends Component
{
    use WithPagination;

    #[Url(as: 'etapa')]
    public string $stage = '';

    #[Url(as: 'situacao')]
    public string $situation = '';

    #[Url(as: 'cobrador')]
    public string $collectorId = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('use-collector-desk'), 403);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function completeTask(int $taskId, DebtLifecycleService $lifecycle): void
    {
        // Only tasks this user may see can be completed (ids come from the browser).
        $task = $this->tasksQuery()->whereKey($taskId)->firstOrFail();
        $lifecycle->completeTask($task, $this->user());
    }

    private function user(): User
    {
        return auth()->user();
    }

    private function tasksQuery(): Builder
    {
        return CollectionTask::query()
            ->dueTodayOrOverdue()
            ->when($this->user()->isCollectorOnly(), fn (Builder $q) => $q->forAssignee($this->user()));
    }

    public function render(): View
    {
        $user = $this->user();

        $portfolio = Debt::query()
            ->with(['school', 'student', 'guardian', 'activeAssignment.collector', 'agreements'])
            ->withCount(['collectionTasks as pending_tasks_count' => fn (Builder $q) => $q->pending()])
            ->when($user->isCollectorOnly(), fn (Builder $q) => $q->assignedTo($user), fn (Builder $q) => $q->whereHas('activeAssignment'))
            // Only known values reach the query (they come from the URL).
            ->when(array_key_exists($this->stage, Debt::STAGES), fn (Builder $q) => $q->where('stage', $this->stage))
            ->when(array_key_exists($this->situation, Debt::SITUATIONS), fn (Builder $q) => $q->where('situation', $this->situation))
            ->when(! $user->isCollectorOnly() && ctype_digit($this->collectorId), fn (Builder $q) => $q->whereHas('activeAssignment', fn (Builder $a) => $a->where('collector_id', (int) $this->collectorId)))
            ->latest()
            ->paginate(20);

        return view('livewire.app.collector-desk', [
            'tasks' => $this->tasksQuery()->with(['debt.student', 'debt.guardian', 'assignee'])->orderBy('due_at')->get(),
            'portfolio' => $portfolio,
            'collectors' => $user->isCollectorOnly() ? [] : User::role('collector')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }
}
