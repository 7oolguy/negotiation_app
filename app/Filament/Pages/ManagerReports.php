<?php

namespace App\Filament\Pages;

use App\Models\School;
use App\Models\User;
use App\Services\ManagerReportService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Throwable;
use UnitEnum;

/**
 * Relatórios gerenciais: actions by channel, recovery by school, collector
 * productivity and aging of the open balance. Read-only, managers only.
 */
class ManagerReports extends Page
{
    protected string $view = 'filament.pages.manager-reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::ChartBar;

    protected static ?string $navigationLabel = 'Relatórios Gerenciais';

    protected static ?string $title = 'Relatórios Gerenciais';

    protected static string|UnitEnum|null $navigationGroup = 'Gestão';

    protected static ?string $slug = 'manager-reports';

    /** Inclusive period, Y-m-d. */
    public string $from = '';

    public string $to = '';

    /** Empty = every school. */
    public string $schoolId = '';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        if (! $user instanceof User || $user->isSchoolScoped()) {
            return false;
        }

        return $user->hasAnyRole(['super_admin', 'superadmin', 'manager'])
            || $user->can('View:ManagerReports');
    }

    public function mount(): void
    {
        $this->from = CarbonImmutable::today()->startOfMonth()->toDateString();
        $this->to = CarbonImmutable::today()->toDateString();
    }

    /** @return array<int, string> */
    public function schoolOptions(): array
    {
        return School::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * Livewire state is client-controlled: re-validate on every render and
     * return null for an unusable period instead of throwing.
     */
    public function report(): ?array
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

        $schoolId = $this->schoolId !== '' && array_key_exists((int) $this->schoolId, $this->schoolOptions())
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
}
