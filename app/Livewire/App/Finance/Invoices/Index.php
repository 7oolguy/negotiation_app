<?php

namespace App\Livewire\App\Finance\Invoices;

use App\Livewire\App\Finance\Concerns\OperatesAsFinance;
use App\Models\CommissionInvoice;
use App\Models\School;
use App\Services\MonthlyClosingService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Faturas de comissão plus "Fechar mês". Invoices are created only by
 * MonthlyClosingService (ended months only; a retry returns the same invoice).
 */
#[Layout('components.layouts.app')]
#[Title('Faturas de comissão')]
class Index extends Component
{
    use OperatesAsFinance, WithPagination;

    #[Url(as: 'escola')]
    public string $filterSchoolId = '';

    /** "Fechar mês" form. */
    public string $schoolId = '';

    public string $month = '';

    public function boot(): void
    {
        Gate::authorize('viewAny', CommissionInvoice::class);
    }

    public function updatedFilterSchoolId(): void
    {
        $this->resetPage();
    }

    protected function prefill(): void
    {
        $this->schoolId = '';
        $this->month = CarbonImmutable::today()->startOfMonth()->subMonthNoOverflow()->toDateString();
    }

    /** Last 12 months that have already ended (the service refuses the current one anyway). */
    public static function closableMonths(): array
    {
        return collect(range(1, 12))
            ->map(fn (int $i) => CarbonImmutable::today()->startOfMonth()->subMonthsNoOverflow($i))
            ->mapWithKeys(fn (CarbonImmutable $m): array => [$m->toDateString() => $m->format('m/Y')])
            ->all();
    }

    public function closeMonth(MonthlyClosingService $closing): void
    {
        $this->validate([
            'schoolId' => ['required', 'integer', 'exists:schools,id'],
            'month' => ['required', 'date_format:Y-m-d'],
        ], [], ['schoolId' => 'escola', 'month' => 'competência']);

        $invoice = null;
        $ok = $this->attempt(function () use ($closing, &$invoice): void {
            $invoice = $closing->close(School::findOrFail((int) $this->schoolId), CarbonImmutable::parse($this->month), $this->user());
        }, 'Mês fechado.');

        if ($ok) {
            $this->flash = $invoice === null
                ? ['tone' => 'info', 'message' => 'Nada a faturar: não há lançamentos liberados até o fim desse mês.']
                : ['tone' => 'success', 'message' => "Mês fechado: fatura #{$invoice->id} gerada."];
        }
    }

    public function render(): View
    {
        return view('livewire.app.finance.invoices.index', [
            'invoices' => CommissionInvoice::query()
                ->with('school')
                ->withCount('lines')
                ->when(ctype_digit($this->filterSchoolId), fn (Builder $q) => $q->where('school_id', (int) $this->filterSchoolId))
                ->orderByDesc('period_start')
                ->orderByDesc('id')
                ->paginate(25),
            'schools' => School::query()->orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }
}
