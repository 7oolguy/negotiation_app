<?php

namespace App\Livewire\App\Finance;

use App\Livewire\App\Finance\Concerns\OperatesAsFinance;
use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Services\AttributionService;
use App\Support\MoneyInput;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Fila de atribuição: finance decides whether each recovered payment is
 * attributable to documented collection work (manual for every payment until
 * the commercial rules exist). All rules live in AttributionService.
 */
#[Layout('components.layouts.app')]
#[Title('Fila de atribuição')]
class Attributions extends Component
{
    use OperatesAsFinance, WithPagination;

    /** Defaults to the pending queue; '' shows every decision. */
    #[Url]
    public string $status = AttributionDecision::STATUS_PENDING;

    /** @var list<string> collection actions cited as evidence */
    public array $actionIds = [];

    /** Commission base in reais. */
    public string $eligible = '';

    public string $reason = '';

    public function boot(): void
    {
        Gate::authorize('viewAny', AttributionDecision::class);
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
        $this->form = null;
    }

    protected function prefill(): void
    {
        $this->reset('actionIds', 'reason', 'eligible');

        if (str_starts_with((string) $this->form, 'attribute:')) {
            // Same default as before: the whole net amount; the reviewer lowers it if part is not commissionable.
            $this->eligible = self::reais(self::net($this->decision($this->formId())));
        }
    }

    public function attribute(int $id, AttributionService $attribution): void
    {
        $decision = $this->decision($id);
        $this->validate([
            'actionIds' => ['required', 'array', 'min:1'],
            'actionIds.*' => ['integer'],
            'eligible' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:5000'],
        ], [], ['actionIds' => 'ações de cobrança', 'eligible' => 'base da comissão', 'reason' => 'justificativa']);

        $cents = MoneyInput::toCents($this->eligible);
        if (! $cents) {
            $this->addError('eligible', 'Informe um valor válido, ex.: 250,00.');

            return;
        }

        // Evidence ids come from the browser: the service accepts only actions of this debt done before the payment.
        $this->attempt(fn () => $attribution->decide($decision, true, $this->user(), $this->reason, array_map('intval', $this->actionIds), $cents),
            'Recuperação atribuída.');
    }

    public function notAttribute(int $id, AttributionService $attribution): void
    {
        $decision = $this->decision($id);
        $this->validate(['reason' => ['required', 'string', 'max:5000']], [], ['reason' => 'justificativa']);

        $this->attempt(fn () => $attribution->decide($decision, false, $this->user(), $this->reason), 'Marcado como não atribuído.');
    }

    private function decision(int $id): AttributionDecision
    {
        return AttributionDecision::with('allocation.transaction')->findOrFail($id);
    }

    private static function net(AttributionDecision $d): int
    {
        return $d->allocation->amount_cents - $d->allocation->reversedCents();
    }

    /** Actions of the decision's debt registered up to the payment (the only ones the service accepts). */
    private function evidenceOptions(AttributionDecision $d): Collection
    {
        return CollectionAction::query()
            ->where('debt_id', $d->debt_id)
            ->where('acted_at', '<=', $d->allocation->transaction->paid_at)
            ->orderByDesc('acted_at')
            ->get();
    }

    public function render(): View
    {
        $decisions = AttributionDecision::query()
            ->with(['allocation.transaction', 'debt.school', 'debt.student', 'decider'])
            ->when(array_key_exists($this->status, AttributionDecision::STATUSES), fn (Builder $q) => $q->where('status', $this->status))
            ->latest()
            ->paginate(25);

        $open = str_starts_with((string) $this->form, 'attribute:') ? $decisions->firstWhere('id', $this->formId()) : null;

        return view('livewire.app.finance.attributions', [
            'decisions' => $decisions,
            'net' => fn (AttributionDecision $d): int => self::net($d),
            'evidence' => $open ? $this->evidenceOptions($open) : collect(),
        ]);
    }
}
