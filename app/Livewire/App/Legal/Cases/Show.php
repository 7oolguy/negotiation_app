<?php

namespace App\Livewire\App\Legal\Cases;

use App\Livewire\App\Legal\Concerns\RunsJudicialStages;
use App\Models\JudicialCase;
use App\Models\JudicialCaseEvent;
use App\Models\User;
use App\Services\LegalEscalationService;
use App\Support\MoneyInput;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Judicial case page (legal team only): case data, stage actions and the
 * deadlines/hearings/expenses/movements log. Rules in LegalEscalationService.
 */
#[Layout('components.layouts.app')]
class Show extends Component
{
    use RunsJudicialStages;

    public JudicialCase $case;

    /** Open form: "event" or a stage form "{action}:{caseId}"; null when closed. */
    public ?string $form = null;

    /** @var array{tone: string, message: string}|null */
    public ?array $flash = null;

    public string $eventType = '';

    public string $eventTitle = '';

    public string $occursAt = '';

    /** Expense amount typed in reais ("1.234,56"). */
    public string $amount = '';

    public string $eventNotes = '';

    /** Events list filter by type ('' = all). */
    #[Url(as: 'tipo')]
    public string $typeFilter = '';

    public function mount(JudicialCase $case): void
    {
        $this->case = $case;
        $this->authorizeCase();
    }

    // Re-checked on every request: Livewire state is client-controlled.
    public function hydrate(): void
    {
        $this->authorizeCase();
    }

    private function authorizeCase(): void
    {
        Gate::authorize('view', $this->case); // LegalOnly: legal team and managers only
    }

    public function show(string $form): void
    {
        $this->form = $form;
        $this->flash = null;
        $this->resetValidation();
        $this->prefillStage();
        $this->occursAt = now()->format('Y-m-d\TH:i');
    }

    public function addEvent(LegalEscalationService $legal): void
    {
        $this->validate([
            'eventType' => ['required', 'in:'.implode(',', array_keys(JudicialCaseEvent::TYPES))],
            'eventTitle' => ['required', 'string', 'max:255'],
            'occursAt' => ['required', 'date'],
            'amount' => ['required_if:eventType,'.JudicialCaseEvent::TYPE_EXPENSE, 'nullable', 'string'],
            'eventNotes' => ['nullable', 'string', 'max:5000'],
        ], [], ['eventType' => 'tipo', 'eventTitle' => 'descrição', 'occursAt' => 'data', 'amount' => 'valor']);

        $amount = null;
        if ($this->eventType === JudicialCaseEvent::TYPE_EXPENSE) {
            $amount = MoneyInput::toCents($this->amount);
            if ($amount === null) {
                $this->addError('amount', 'Valor inválido, ex.: 150,00.');

                return;
            }
        }

        $this->attempt(fn () => $legal->addCaseEvent($this->case, [
            'type' => $this->eventType,
            'title' => $this->eventTitle,
            'occurs_at' => $this->occursAt,
            'amount_cents' => $amount,
            'notes' => $this->eventNotes ?: null,
        ], $this->user()), 'Evento lançado.', ['form', 'eventType', 'eventTitle', 'amount', 'eventNotes']);
    }

    public function completeEvent(int $id, LegalEscalationService $legal): void
    {
        $event = $this->case->events()->whereKey($id)->firstOrFail(); // events of THIS case only
        $this->attempt(fn () => $legal->completeCaseEvent($event, $this->user()), 'Evento concluído.');
    }

    /** Stage actions act on this page's case only (ids come from the browser). */
    protected function judicialCase(int $id): JudicialCase
    {
        abort_unless($id === $this->case->id, 404);

        return $this->case;
    }

    private function user(): User
    {
        return auth()->user();
    }

    private function attempt(callable $call, string $success, array $resetFields = []): bool
    {
        try {
            $call();
        } catch (DomainException $e) {
            $this->flash = ['tone' => 'danger', 'message' => $e->getMessage()];

            return false;
        }

        $resetFields && $this->reset($resetFields);
        $this->flash = ['tone' => 'success', 'message' => $success];
        $this->case->refresh();

        return true;
    }

    public function render(): View
    {
        $this->case->load(['debt.school', 'debt.guardian', 'reviewer']);

        return view('livewire.app.legal.cases.show', [
            'events' => $this->case->events()
                ->when(array_key_exists($this->typeFilter, JudicialCaseEvent::TYPES), fn ($q) => $q->where('type', $this->typeFilter))
                ->latest('occurs_at')->get(),
            'canAddEvents' => in_array($this->case->stage, [JudicialCase::STAGE_FILING_APPROVED, JudicialCase::STAGE_FILED], true),
        ])->title('Caso judicial'.($this->case->case_number ? ' '.$this->case->case_number : ' #'.$this->case->id));
    }
}
