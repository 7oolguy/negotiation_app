<?php

namespace App\Livewire\App;

use App\Filament\Pages\CollectorWorkspace;
use App\Models\CollectionTask;
use App\Models\Debt;
use App\Models\User;
use App\Services\DebtLifecycleService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Mesa do Cobrador: tasks due today (and overdue) plus the assigned portfolio.
 * Collectors see only their own cases; managers see every active assignment.
 * Access rule reused from the Filament page it replaces.
 */
#[Layout('components.layouts.app')]
#[Title('Mesa do Cobrador')]
class CollectorDesk extends Component
{
    use WithPagination;

    #[Url]
    public string $status = '';

    #[Url(as: 'retencao')]
    public string $paused = '';

    #[Url(as: 'cobrador')]
    public string $collectorId = '';

    public function boot(): void
    {
        abort_unless(CollectorWorkspace::canAccess(), 403);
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
            ->with(['school', 'student', 'guardian', 'activeAssignment.collector'])
            ->withCount(['collectionTasks as pending_tasks_count' => fn (Builder $q) => $q->pending()])
            ->when($user->isCollectorOnly(), fn (Builder $q) => $q->assignedTo($user), fn (Builder $q) => $q->whereHas('activeAssignment'))
            ->when(array_key_exists($this->status, Debt::STATUSES), fn (Builder $q) => $q->where('status', $this->status))
            ->when($this->paused === '1', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('is_disputed', true)->orWhere('is_suspended', true)->orWhere('under_payment_verification', true)))
            ->when($this->paused === '0', fn (Builder $q) => $q->where('is_disputed', false)->where('is_suspended', false)->where('under_payment_verification', false))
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
