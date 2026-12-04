<?php

namespace App\Livewire\App;

use App\Livewire\App\Finance\Concerns\OperatesAsFinance;
use App\Models\Debt;
use App\Models\Expense;
use App\Models\School;
use App\Services\LegalEscalationService;
use App\Services\PaymentService;
use App\Services\SchoolStatementService;
use App\Support\MoneyInput;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Prestação de contas for the office: one school and month, the fees on
 * what the school received, the authorized expenses, and closing the month.
 * Finance closes; finance and the legal team record expenses. Rules live in
 * SchoolStatementService.
 */
#[Layout('components.layouts.app')]
#[Title('Prestação de contas')]
class Statements extends Component
{
    use OperatesAsFinance, WithFileUploads;

    #[Url(as: 'escola')]
    public string $schoolId = '';

    /** First day of the month, Y-m-d. */
    #[Url(as: 'mes')]
    public string $month = '';

    // New expense
    public string $description = '';

    public string $amount = '';

    public string $incurredOn = '';

    public string $authorization = '';

    public string $caseReference = '';

    /** @var TemporaryUploadedFile|null */
    public $evidence = null;

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless(PaymentService::isFinance($user) || LegalEscalationService::isLegalUser($user), 403);
    }

    public function mount(): void
    {
        $this->schoolId = array_key_exists((int) $this->schoolId, $this->schoolOptions()) ? $this->schoolId : (string) array_key_first($this->schoolOptions());
        // Default: last month, the one usually being closed.
        $this->month = array_key_exists($this->month, $this->monthOptions()) ? $this->month : CarbonImmutable::today()->startOfMonth()->subMonthNoOverflow()->toDateString();
    }

    /** @return array<int, string> */
    public function schoolOptions(): array
    {
        return School::orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, string> last 12 months, current first */
    public function monthOptions(): array
    {
        return collect(range(0, 11))
            ->map(fn (int $i) => CarbonImmutable::today()->startOfMonth()->subMonthsNoOverflow($i))
            ->mapWithKeys(fn (CarbonImmutable $m): array => [$m->toDateString() => $m->format('m/Y')])
            ->all();
    }

    protected function prefill(): void
    {
        $this->reset('description', 'amount', 'authorization', 'caseReference', 'evidence');
        $this->incurredOn = min(CarbonImmutable::parse($this->month)->endOfMonth(), CarbonImmutable::today())->toDateString();
    }

    public function addExpense(SchoolStatementService $statements): void
    {
        $this->validate([
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'string'],
            'incurredOn' => ['required', 'date'],
            'authorization' => ['required', 'string', 'max:2000'],
            'caseReference' => ['nullable', 'string', 'max:255'],
            'evidence' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ], [], ['description' => 'despesa', 'amount' => 'valor', 'incurredOn' => 'data', 'authorization' => 'autorização', 'evidence' => 'comprovante']);

        $cents = MoneyInput::toCents($this->amount);
        if (! $cents) {
            $this->addError('amount', 'Informe um valor válido, ex.: 350,00.');

            return;
        }

        // The case is optional and typed by its reference; it must belong to this school.
        $debtId = null;
        if (filled($this->caseReference)) {
            $debtId = Debt::where('school_id', (int) $this->schoolId)->where('external_reference', trim($this->caseReference))->value('id');
            if (! $debtId) {
                $this->addError('caseReference', 'Nenhum caso desta escola com essa referência.');

                return;
            }
        }

        $path = $this->evidence?->store('expense-evidence', 'private');
        $ok = $this->attempt(fn () => $statements->addExpense(School::findOrFail((int) $this->schoolId), array_filter([
            'description' => $this->description,
            'amount_cents' => $cents,
            'incurred_on' => $this->incurredOn,
            'authorization' => $this->authorization,
            'debt_id' => $debtId,
            'evidence_path' => $path,
            'evidence_original_name' => $this->evidence?->getClientOriginalName(),
        ]), $this->user()), 'Despesa registrada.');

        // A refused expense must not leave an orphan file on the private disk.
        if (! $ok && $path) {
            Storage::disk('private')->delete($path);
        }
    }

    public function removeExpense(int $id, SchoolStatementService $statements): void
    {
        $expense = Expense::where('school_id', (int) $this->schoolId)->findOrFail($id);
        $this->attempt(fn () => $statements->removeExpense($expense, $this->user()), 'Despesa removida.');
    }

    public function close(SchoolStatementService $statements): void
    {
        $this->attempt(fn () => $statements->close(School::findOrFail((int) $this->schoolId), CarbonImmutable::parse($this->month), $this->user()),
            'Mês fechado. Os valores foram congelados.');
    }

    public function render(): View
    {
        // School and month come from the URL: only known options reach the service.
        $valid = array_key_exists((int) $this->schoolId, $this->schoolOptions()) && array_key_exists($this->month, $this->monthOptions());
        $statement = $valid ? app(SchoolStatementService::class)->forMonth((int) $this->schoolId, CarbonImmutable::parse($this->month)) : null;

        return view('livewire.app.statements', [
            'statement' => $statement,
            'exportMonth' => substr($this->month, 0, 7),
            'canClose' => PaymentService::isFinance($this->user()),
            'isPastMonth' => CarbonImmutable::parse($this->month ?: 'today')->lt(CarbonImmutable::today()->startOfMonth()),
        ]);
    }
}
