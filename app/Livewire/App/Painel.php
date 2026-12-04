<?php

namespace App\Livewire\App;

use App\Models\CollectionTask;
use App\Models\School;
use App\Models\User;
use App\Services\AgreementService;
use App\Services\DebtLifecycleService;
use App\Services\PendingWork;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Painel: the staff home. One list of what waits on this user (PendingWork),
 * filtered by type, school, horizon and (managers) responsible collector.
 * Each item links to the case at the place where it is worked.
 */
#[Layout('components.layouts.app')]
class Painel extends Component
{
    public const HORIZONS = ['0' => 'Até hoje', '7' => 'Próximos 7 dias', '30' => 'Próximos 30 dias'];

    #[Url(as: 'tipo')]
    public string $type = '';

    #[Url(as: 'escola')]
    public string $schoolId = '';

    #[Url(as: 'prazo')]
    public string $days = '7';

    #[Url(as: 'responsavel')]
    public string $collectorId = '';

    public function completeTask(int $taskId, DebtLifecycleService $lifecycle): void
    {
        $task = CollectionTask::pending()->findOrFail($taskId);
        Gate::authorize('update', $task); // collectors only complete their own tasks
        $lifecycle->completeTask($task, $this->user());
    }

    private function user(): User
    {
        return auth()->user();
    }

    private function isManager(): bool
    {
        return $this->user()->hasAnyRole(AgreementService::APPROVER_ROLES);
    }

    public function render(): View
    {
        // URL values are only used when they are known options.
        $schools = School::orderBy('name')->pluck('name', 'id')->all();
        // whereHas, not User::role(): that throws when the role does not exist yet (fresh install).
        $collectors = $this->isManager() ? User::whereHas('roles', fn ($q) => $q->where('name', 'collector'))->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all() : [];

        $all = app(PendingWork::class)->for($this->user(), [
            'school_id' => array_key_exists((int) $this->schoolId, $schools) ? (int) $this->schoolId : null,
            'collector_id' => array_key_exists((int) $this->collectorId, $collectors) ? (int) $this->collectorId : null,
            'days' => array_key_exists($this->days, self::HORIZONS) ? (int) $this->days : 7,
        ]);

        return view('livewire.app.painel', [
            'counts' => $all->countBy('type'),
            'items' => array_key_exists($this->type, PendingWork::TYPES) ? $all->where('type', $this->type)->values() : $all,
            'schools' => $schools,
            'collectors' => $collectors,
        ])->title('Olá, '.$this->user()->name);
    }
}
