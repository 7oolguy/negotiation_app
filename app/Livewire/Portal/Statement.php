<?php

namespace App\Livewire\Portal;

use App\Services\SchoolStatementService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Prestação de contas: charged / negotiated / received for one of the user's
 * schools in a month, with the confirmed receipts and CSV/PDF export.
 */
#[Layout('components.layouts.portal')]
#[Title('Prestação de contas')]
class Statement extends Component
{
    #[Url(as: 'escola')]
    public ?int $schoolId = null;

    /** First day of the month, Y-m-d. */
    #[Url(as: 'mes')]
    public string $month = '';

    public function mount(): void
    {
        $this->schoolId ??= (int) array_key_first($this->schoolOptions());
        $this->month = $this->month ?: CarbonImmutable::today()->startOfMonth()->toDateString();
    }

    /** @return array<int, string> */
    public function schoolOptions(): array
    {
        return auth()->user()->schools()->orderBy('name')->pluck('schools.name', 'schools.id')->all();
    }

    /** @return array<string, string> last 12 months, current first */
    public function monthOptions(): array
    {
        return collect(range(0, 11))
            ->map(fn (int $i) => CarbonImmutable::today()->startOfMonth()->subMonthsNoOverflow($i))
            ->mapWithKeys(fn (CarbonImmutable $m): array => [$m->toDateString() => $m->format('m/Y')])
            ->all();
    }

    public function render(): View
    {
        // School and month come from the URL: only the user's own schools and the listed months are accepted.
        $valid = array_key_exists((int) $this->schoolId, $this->schoolOptions()) && array_key_exists($this->month, $this->monthOptions());

        return view('livewire.portal.statement', [
            'statement' => $valid ? app(SchoolStatementService::class)->forMonth((int) $this->schoolId, CarbonImmutable::parse($this->month)) : null,
            'exportMonth' => substr($this->month, 0, 7),
        ]);
    }
}
