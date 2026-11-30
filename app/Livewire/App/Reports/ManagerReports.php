<?php

namespace App\Livewire\App\Reports;

use App\Models\School;
use App\Services\ManagerReportService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * Relatórios gerenciais: actions by channel, recovery by school, collector
 * productivity and aging of the open balance. Read-only; figures come from
 * ManagerReportService, access is the view-manager-reports gate.
 */
#[Layout('components.layouts.app')]
#[Title('Relatórios gerenciais')]
class ManagerReports extends Component
{
    /** Inclusive period, Y-m-d. */
    #[Url(as: 'de')]
    public string $from = '';

    #[Url(as: 'ate')]
    public string $to = '';

    /** Empty = every school. */
    #[Url(as: 'escola')]
    public string $schoolId = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('view-manager-reports'), 403);
    }

    public function mount(): void
    {
        // Defaults only when the URL did not bring a period.
        $this->from = $this->from ?: CarbonImmutable::today()->startOfMonth()->toDateString();
        $this->to = $this->to ?: CarbonImmutable::today()->toDateString();
    }

    /**
     * Filters come from the URL / client: re-validate on every render and
     * return null for an unusable period instead of throwing. An unknown
     * school id falls back to every school.
     *
     * @param  array<int, string>  $schools
     */
    private function report(array $schools): ?array
    {
        try {
            $from = CarbonImmutable::createFromFormat('!Y-m-d', $this->from);
            $to = CarbonImmutable::createFromFormat('!Y-m-d', $this->to);
        } catch (Throwable) {
            return null;
        }

        if (! $from || ! $to || $from->greaterThan($to)) {
            return null;
        }

        $schoolId = ctype_digit($this->schoolId) && array_key_exists((int) $this->schoolId, $schools)
            ? (int) $this->schoolId
            : null;

        $service = app(ManagerReportService::class);

        return [
            'channels' => $service->byChannel($from, $to, $schoolId),
            'schools' => $service->recoveryBySchool($from, $to, $schoolId),
            'collectors' => $service->byCollector($from, $to, $schoolId),
            'aging' => $service->aging(CarbonImmutable::today(), $schoolId),
        ];
    }

    public function render(): View
    {
        $schools = School::query()->orderBy('name')->pluck('name', 'id')->all();

        return view('livewire.app.reports.manager-reports', [
            'schools' => $schools,
            'r' => $this->report($schools),
        ]);
    }
}
