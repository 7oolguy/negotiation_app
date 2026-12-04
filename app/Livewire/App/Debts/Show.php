<?php

namespace App\Livewire\App\Debts;

use App\Livewire\App\Debts\Concerns\OperatesOnDebt;
use App\Models\CollectionAction;
use App\Models\CollectionTask;
use App\Models\Debt;
use App\Models\DebtAssignment;
use App\Models\Payment;
use App\Models\User;
use App\Services\DebtLifecycleService;
use App\Services\LegalEscalationService;
use App\Services\PaymentService;
use App\Support\CaseTimeline;
use App\Support\MoneyInput;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * The case page for the operations team: where the case is on the line
 * (stage bar), one "next step" for that place, the other actions in a menu,
 * and one timeline of everything that happened. Agreements and the legal
 * tabs are child components. Every write goes through the services.
 */
#[Layout('components.layouts.app')]
class Show extends Component
{
    use OperatesOnDebt, WithFileUploads;

    public const TABS = ['historico' => 'Linha do tempo', 'tarefas' => 'Tarefas', 'acordos' => 'Acordos', 'pagamentos' => 'Pagamentos', 'responsavel' => 'Responsável'];

    /** Shown (and reachable) only for the legal team: legal records are privileged. */
    public const LEGAL_TABS = ['serasa' => 'Serasa', 'notificacoes' => 'Notificações', 'judicial' => 'Judicial'];

    /** Legal tab that works each legal stage (the "next step" for the legal team). */
    private const STAGE_TABS = [Debt::STAGE_SERASA => 'serasa', Debt::STAGE_EXTRAJUDICIAL => 'notificacoes', Debt::STAGE_JUDICIAL => 'judicial'];

    /** Panels the page can open (one at a time). */
    private const PANELS = ['log', 'verify', 'advance', 'suspend', 'resume', 'close', 'assign', 'task', 'report'];

    #[Url(as: 'aba')]
    public string $tab = 'historico';

    /** Open action form (one of PANELS) or null. */
    public ?string $panel = null;

    // Log a contact
    public string $channel = CollectionAction::CHANNEL_WHATSAPP;

    public string $outcome = 'contacted';

    public bool $isInternal = false;

    public string $notes = '';

    /** @var TemporaryUploadedFile|null */
    public $evidence = null;

    public bool $followup = false;

    public string $followupTitle = '';

    public string $followupDueAt = '';

    // Stage and situation: one reason field shared by verify/advance/suspend/resume/close
    public string $reason = '';

    public string $suspensionReason = 'disputed';

    // Assignment
    public string $collectorId = '';

    public string $assignNotes = '';

    // Task
    public string $taskTitle = '';

    public string $taskDueAt = '';

    public string $taskPriority = 'normal';

    public string $taskAssignee = '';

    public string $taskDescription = '';

    // Payment record (checked by finance before it counts)
    public string $reportAmount = '';

    public string $reportPaidOn = '';

    public string $reportMethod = '';

    public string $reportReceivedBy = Payment::RECEIVED_BY_SCHOOL;

    /** @var TemporaryUploadedFile|null */
    public $reportEvidence = null;

    public function open(string $panel): void
    {
        $this->panel = in_array($panel, self::PANELS, true) ? $panel : null;
        $this->flash = null;
        $this->resetValidation();
        $this->taskDueAt = now()->addDay()->format('Y-m-d\TH:i');
        $this->taskAssignee = (string) ($this->debt->activeAssignment?->collector_id ?? auth()->id());
        $this->reportPaidOn = today()->toDateString();
    }

    public function logAction(DebtLifecycleService $lifecycle): void
    {
        $this->validate([
            'channel' => ['required', 'in:'.implode(',', array_keys(CollectionAction::CHANNELS))],
            'outcome' => ['required', 'in:'.implode(',', array_keys(CollectionAction::OUTCOMES))],
            'notes' => ['nullable', 'string', 'max:5000'],
            'evidence' => ['nullable', 'file', 'max:10240'],
            'followupTitle' => ['required_if:followup,true', 'nullable', 'string', 'max:255'],
            'followupDueAt' => ['required_if:followup,true', 'nullable', 'date'],
        ], [], ['followupTitle' => 'título da tarefa', 'followupDueAt' => 'prazo do retorno', 'evidence' => 'evidência']);

        $this->attempt(function () use ($lifecycle): void {
            $action = $lifecycle->logAction($this->debt, [
                'channel' => $this->channel,
                'outcome' => $this->outcome,
                'is_internal' => $this->isInternal,
                'notes' => $this->notes ?: null,
                'evidence_path' => $this->evidence?->store('collection-evidence', 'private'),
                'evidence_original_name' => $this->evidence?->getClientOriginalName(),
            ], $this->user());

            if ($this->followup) {
                $lifecycle->scheduleTask(
                    debt: $this->debt,
                    assignee: $this->debt->activeAssignment?->collector ?? $this->user(),
                    title: $this->followupTitle,
                    dueAt: CarbonImmutable::parse($this->followupDueAt),
                    sourceAction: $action,
                );
            }
        }, 'Ação registrada.', ['panel', 'notes', 'isInternal', 'evidence', 'followup', 'followupTitle', 'followupDueAt']);
    }

    public function verify(DebtLifecycleService $lifecycle): void
    {
        $this->attempt(fn () => $lifecycle->verify($this->debt, $this->user(), $this->reason ?: null), 'Dívida conferida: liberada para cobrança.', ['panel', 'reason']);
    }

    public function advance(DebtLifecycleService $lifecycle): void
    {
        $this->attempt(fn () => $lifecycle->advance($this->debt, $this->reason, $this->user()),
            'Caso encaminhado para '.(Debt::STAGES[$this->debt->nextStage()] ?? 'a próxima etapa').'.', ['panel', 'reason']);
    }

    public function suspend(DebtLifecycleService $lifecycle): void
    {
        $this->validate(['suspensionReason' => ['required', 'in:'.implode(',', array_keys(Debt::SUSPENSION_REASONS))]], [], ['suspensionReason' => 'motivo']);

        $this->attempt(fn () => $lifecycle->suspend($this->debt, $this->suspensionReason, $this->reason ?: null, $this->user()),
            'Cobrança suspensa.', ['panel', 'reason']);
    }

    public function resume(DebtLifecycleService $lifecycle): void
    {
        $this->attempt(fn () => $lifecycle->resume($this->debt, $this->reason, $this->user()), 'Cobrança retomada.', ['panel', 'reason']);
    }

    public function close(DebtLifecycleService $lifecycle): void
    {
        // Writing a case off is a management decision (same people who assign collectors).
        Gate::authorize('create', DebtAssignment::class);

        $this->attempt(fn () => $lifecycle->close($this->debt, $this->reason, $this->user()), 'Caso encerrado.', ['panel', 'reason']);
    }

    public function assign(DebtLifecycleService $lifecycle): void
    {
        Gate::authorize('create', DebtAssignment::class);
        $this->validate(['collectorId' => ['required', 'in:'.implode(',', array_keys($this->collectorOptions()))]], [], ['collectorId' => 'cobrador']);

        $this->attempt(fn () => $lifecycle->assignCollector(
            debt: $this->debt,
            collector: User::findOrFail((int) $this->collectorId),
            assignedBy: $this->user(),
            notes: $this->assignNotes ?: null,
        ), 'Responsável definido.', ['panel', 'collectorId', 'assignNotes']);
    }

    public function endAssignment(DebtLifecycleService $lifecycle): void
    {
        $assignment = $this->debt->activeAssignment;
        abort_unless($assignment !== null, 404);
        Gate::authorize('delete', $assignment);

        $this->attempt(fn () => $lifecycle->endAssignment($this->debt, 'manual_end', $this->user()), 'Caso sem responsável.');
    }

    /**
     * Record a payment the guardian made (to the school or to the office). It
     * is only a record: finance checks it before it counts as money.
     */
    public function reportPayment(PaymentService $payments): void
    {
        $this->validate([
            'reportAmount' => ['required', 'string'],
            'reportPaidOn' => ['required', 'date', 'before_or_equal:today'],
            'reportMethod' => ['nullable', 'in:'.implode(',', array_keys(Payment::METHODS))],
            'reportReceivedBy' => ['required', 'in:'.implode(',', array_keys(Payment::RECEIVERS))],
            'reportEvidence' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ], [], ['reportAmount' => 'valor', 'reportPaidOn' => 'data do pagamento', 'reportMethod' => 'forma', 'reportReceivedBy' => 'recebido por', 'reportEvidence' => 'comprovante']);

        $cents = MoneyInput::toCents($this->reportAmount);
        if (! $cents) {
            $this->addError('reportAmount', 'Informe um valor válido, ex.: 1.250,00.');

            return;
        }

        $path = $this->reportEvidence?->store('payment-evidence', 'private');

        $ok = $this->attempt(fn () => $payments->record($this->debt, $cents, CarbonImmutable::parse($this->reportPaidOn), $this->reportReceivedBy, $this->user(), array_filter([
            'method' => $this->reportMethod ?: null,
            'evidence_path' => $path,
            'evidence_original_name' => $this->reportEvidence?->getClientOriginalName(),
        ])), 'Pagamento registrado. Aguardando conferência do financeiro.', ['panel', 'reportAmount', 'reportMethod', 'reportEvidence']);

        // A refused report must not leave an orphan receipt on the private disk.
        if (! $ok && $path) {
            Storage::disk('private')->delete($path);
        }
    }

    public function scheduleTask(DebtLifecycleService $lifecycle): void
    {
        $this->validate([
            'taskTitle' => ['required', 'string', 'max:255'],
            'taskDueAt' => ['required', 'date'],
            'taskPriority' => ['required', 'in:'.implode(',', array_keys(CollectionTask::PRIORITIES))],
            'taskAssignee' => ['required', 'in:'.implode(',', array_keys($this->staffOptions()))],
        ], [], ['taskTitle' => 'título', 'taskDueAt' => 'prazo', 'taskAssignee' => 'responsável']);

        $this->attempt(fn () => $lifecycle->scheduleTask(
            debt: $this->debt,
            assignee: User::findOrFail((int) $this->taskAssignee),
            title: $this->taskTitle,
            dueAt: CarbonImmutable::parse($this->taskDueAt),
            description: $this->taskDescription ?: null,
            priority: $this->taskPriority,
        ), 'Tarefa agendada.', ['panel', 'taskTitle', 'taskDescription', 'taskPriority']);
    }

    public function completeTask(int $taskId, DebtLifecycleService $lifecycle): void
    {
        $task = $this->debt->collectionTasks()->pending()->whereKey($taskId)->firstOrFail();
        Gate::authorize('update', $task); // collectors only complete their own tasks
        $this->attempt(fn () => $lifecycle->completeTask($task, $this->user()), 'Tarefa concluída.');
    }

    /** @return array<int, string> active collectors */
    public function collectorOptions(): array
    {
        return User::role('collector')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> active operations users (task assignees) */
    public function staffOptions(): array
    {
        return User::query()->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['super_admin', 'superadmin', 'manager', 'collector', 'legal', 'finance']))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * The one thing to do next where the case is now: [label, panel] or
     * [label, null, tab]; null when the case is finished.
     *
     * @return array{label: string, panel: ?string, tab: ?string}|null
     */
    public function nextStep(bool $isLegal): ?array
    {
        $step = fn (string $label, ?string $panel, ?string $tab = null): array => compact('label', 'panel', 'tab');

        return match (true) {
            $this->debt->isFinished() => null,
            $this->debt->isSuspended() => $step('Retomar cobrança', 'resume'),
            $this->debt->stage === Debt::STAGE_VERIFICATION => $step('Conferir e liberar para cobrança', 'verify'),
            $isLegal && isset(self::STAGE_TABS[$this->debt->stage]) => $step('Trabalhar '.Debt::STAGES[$this->debt->stage], null, self::STAGE_TABS[$this->debt->stage]),
            default => $step('Registrar contato', 'log'),
        };
    }

    public function render(): View
    {
        $this->debt->load(['school', 'student', 'guardian', 'activeAssignment.collector', 'agreements.installments']);
        $isLegal = LegalEscalationService::isLegalUser($this->user());
        $tabs = $isLegal ? self::TABS + self::LEGAL_TABS : self::TABS;
        // Normalize the property itself: the view reads $tab from it, and a legal tab
        // typed in the URL by someone outside the legal team must fall back.
        $tab = $this->tab = array_key_exists($this->tab, $tabs) ? $this->tab : 'historico';

        return view('livewire.app.debts.show', [
            'tab' => $tab,
            'tabs' => $tabs,
            'next' => $this->nextStep($isLegal),
            'canManage' => Gate::allows('create', DebtAssignment::class),
            'timeline' => $tab === 'historico' ? CaseTimeline::for($this->debt, $isLegal) : collect(),
            'tasks' => $tab === 'tarefas' ? $this->debt->collectionTasks()->with('assignee')->orderByRaw("status = 'pending' desc")->orderBy('due_at')->get() : collect(),
            'assignments' => $tab === 'responsavel' ? $this->debt->assignments()->with(['collector', 'assignedBy'])->latest('assigned_at')->get() : collect(),
            'payments' => $tab === 'pagamentos' ? $this->debt->payments()->with('reporter')->latest('paid_on')->latest('id')->get() : collect(),
            'canReviewPayments' => PaymentService::isFinance($this->user()),
        ])->title($this->debt->guardian?->name ?? "Dívida #{$this->debt->id}");
    }
}
