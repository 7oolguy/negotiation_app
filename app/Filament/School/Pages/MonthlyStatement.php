<?php

namespace App\Filament\School\Pages;

use App\Models\User;
use App\Services\SchoolStatementService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * Prestação de contas: monthly charged / negotiated / received for one of the
 * user's schools, with the confirmed receipts listed and a CSV export.
 */
class MonthlyStatement extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::DocumentText;

    protected static ?string $navigationLabel = 'Prestação de Contas';

    protected static ?string $title = 'Prestação de Contas';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.school.pages.monthly-statement';

    public ?int $schoolId = null;

    public string $month = '';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSchoolScoped();
    }

    public function mount(): void
    {
        $this->schoolId = (int) array_key_first($this->schoolOptions());
        $this->month = CarbonImmutable::today()->startOfMonth()->toDateString();
    }

    /** @return array<int, string> */
    public function schoolOptions(): array
    {
        return Auth::user()->schools()->orderBy('name')->pluck('schools.name', 'schools.id')->all();
    }

    /** @return array<string, string> last 12 months, current first */
    public function monthOptions(): array
    {
        return collect(range(0, 11))
            ->map(fn (int $i) => CarbonImmutable::today()->startOfMonth()->subMonthsNoOverflow($i))
            ->mapWithKeys(fn (CarbonImmutable $m): array => [$m->toDateString() => $m->format('m/Y')])
            ->all();
    }

    /** Statement for the selected school; re-checks access on every render (Livewire state is client-controlled). */
    public function statement(): ?array
    {
        if (! array_key_exists((int) $this->schoolId, $this->schoolOptions()) || ! array_key_exists($this->month, $this->monthOptions())) {
            return null;
        }

        return app(SchoolStatementService::class)->forMonth((int) $this->schoolId, CarbonImmutable::parse($this->month));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('csv')
                ->label('Exportar CSV')
                ->icon(Heroicon::ArrowDownTray)
                ->url(fn (): string => route('school-statements.csv', ['school' => (int) $this->schoolId, 'month' => substr($this->month, 0, 7)])),
            Action::make('pdf')
                ->label('Exportar PDF')
                ->icon(Heroicon::DocumentArrowDown)
                ->color('gray')
                ->url(fn (): string => route('school-statements.pdf', ['school' => (int) $this->schoolId, 'month' => substr($this->month, 0, 7)])),
        ];
    }
}
