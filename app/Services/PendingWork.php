<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\AgreementInstallment;
use App\Models\CollectionTask;
use App\Models\Debt;
use App\Models\ExtrajudicialNotice;
use App\Models\JudicialCase;
use App\Models\JudicialCaseEvent;
use App\Models\Payment;
use App\Models\SerasaRecord;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The Painel (flowchart module 1): everything waiting on one user, in one
 * list, each item pointing at the case and the place where it is worked.
 *
 * Who sees what:
 * - tasks: managers all, everyone else their own;
 * - agreement installments due, cases to check (conferência) and suspended
 *   cases: managers all, collectors only the cases they are responsible for;
 * - agreements awaiting approval: approvers (managers);
 * - legal reviews, approved steps and deadlines: the legal team;
 * - payments to check: finance.
 */
class PendingWork
{
    /** Item types, in the order the Painel shows its counters. */
    public const TYPES = [
        'tasks' => 'Retornos',
        'installments' => 'Parcelas de acordo',
        'approvals' => 'Acordos a aprovar',
        'checks' => 'Conferência',
        'suspended' => 'Suspensos',
        'legal' => 'Jurídico',
        'payments' => 'Pagamentos',
    ];

    /**
     * @param  array{school_id?: ?int, collector_id?: ?int, days?: int}  $filters  days: horizon for due dates (0 = until today)
     * @return Collection<int, array{key: string, type: string, label: string, title: string, detail: ?string, due: ?CarbonImmutable, overdue: bool, debt: ?Debt, url: string, task_id: ?int}>
     */
    public function for(User $user, array $filters = []): Collection
    {
        $today = CarbonImmutable::today();
        $until = $today->addDays(max(0, (int) ($filters['days'] ?? 0)))->endOfDay();
        $isManager = $user->hasAnyRole(AgreementService::APPROVER_ROLES);
        $isCollector = $user->hasRole('collector');

        // School / responsible filters, plus the rule that a collector only sees cases they are responsible for.
        $scopeDebts = function (Builder $q) use ($user, $filters, $isManager): Builder {
            return $q
                ->when($filters['school_id'] ?? null, fn (Builder $q, int $id) => $q->where('school_id', $id))
                ->when($isManager && ($filters['collector_id'] ?? null), fn (Builder $q) => $q->whereHas('activeAssignment', fn (Builder $a) => $a->where('collector_id', $filters['collector_id'])))
                ->when($user->isCollectorOnly(), fn (Builder $q) => $q->assignedTo($user));
        };
        $viaDebt = fn (Builder $q) => $q->whereHas('debt', $scopeDebts);

        $items = collect();
        $push = function (string $type, string $label, string $title, ?Debt $debt, string $url, ?\DateTimeInterface $due = null, ?string $detail = null, ?int $taskId = null, ?string $key = null) use ($items, $today): void {
            $due = $due ? CarbonImmutable::instance($due) : null;
            $items->push([
                'key' => $key ?? $type.'-'.$items->count(), 'type' => $type, 'label' => $label, 'title' => $title, 'detail' => $detail,
                'due' => $due, 'overdue' => $due !== null && $due->lt($today), 'debt' => $debt, 'url' => $url, 'task_id' => $taskId,
            ]);
        };
        $caseUrl = fn (Debt $debt, ?string $tab = null): string => route('app.debts.show', array_filter(['debt' => $debt, 'aba' => $tab]));

        // Retornos: tasks due within the horizon (overdue included).
        $tasks = CollectionTask::query()->pending()->where('due_at', '<=', $until)
            ->with(['debt.guardian', 'debt.student', 'assignee'])
            ->when($isManager, fn (Builder $q) => $q->whereHas('debt', fn (Builder $d) => $scopeDebts($d)), fn (Builder $q) => $q->forAssignee($user))
            ->orderBy('due_at')->get();
        foreach ($tasks as $t) {
            $push('tasks', 'Retorno', $t->title, $t->debt, $caseUrl($t->debt, 'tarefas'), $t->due_at, $isManager ? $t->assignee?->name : null, $t->id, "task-{$t->id}");
        }

        if ($isManager || $isCollector) {
            // Installments of running agreements and promises falling due (or late).
            $installments = AgreementInstallment::query()->whereIn('status', [AgreementInstallment::STATUS_OPEN, AgreementInstallment::STATUS_PARTIAL])
                ->where('due_date', '<=', $until->toDateString())
                ->whereHas('agreement', fn (Builder $a) => $a->where(fn (Builder $a) => $a
                    ->where(fn (Builder $a) => $a->where('kind', Agreement::KIND_AGREEMENT)->where('status', Agreement::STATUS_SIGNED))
                    ->orWhere(fn (Builder $a) => $a->where('kind', Agreement::KIND_PROMISE)->where('status', Agreement::STATUS_APPROVED)))
                    ->whereHas('debt', fn (Builder $d) => $scopeDebts($d)->unfinished()))
                ->with('agreement.debt.guardian')->orderBy('due_date')->get();
            foreach ($installments as $i) {
                $isPromise = $i->agreement->kind === Agreement::KIND_PROMISE;
                $push('installments', $isPromise ? 'Promessa' : 'Parcela de acordo',
                    ($isPromise ? 'Promessa de pagamento' : "Parcela {$i->installment_number} do acordo").' · '.Money::brl($i->remainingCents()),
                    $i->agreement->debt, $caseUrl($i->agreement->debt, 'acordos'), $i->due_date, key: "installment-{$i->id}");
            }

            // Cases waiting for conferência, and suspended ones waiting for the check with the school.
            $cases = Debt::query()->with('guardian')->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('situation', Debt::SITUATION_OPEN)->where('stage', Debt::STAGE_VERIFICATION))
                ->orWhere('situation', Debt::SITUATION_SUSPENDED));
            foreach ($scopeDebts($cases)->oldest()->get() as $d) {
                $d->isSuspended()
                    ? $push('suspended', 'Suspenso', 'Conferir com a escola: '.mb_strtolower(Debt::SUSPENSION_REASONS[$d->suspension_reason] ?? 'motivo não informado'), $d, $caseUrl($d), detail: $d->situation_notes, key: "suspended-{$d->id}")
                    : $push('checks', 'Conferência', 'Conferir dívida antes da cobrança', $d, $caseUrl($d), key: "check-{$d->id}");
            }
        }

        if ($isManager) {
            $approvals = Agreement::query()->where('status', Agreement::STATUS_PENDING_APPROVAL)->where($viaDebt)->with(['debt.guardian', 'creator'])->oldest()->get();
            foreach ($approvals as $a) {
                $push('approvals', 'Aprovação', (Agreement::KINDS[$a->kind] ?? $a->kind).' fora dos limites do contrato', $a->debt, $caseUrl($a->debt, 'acordos'),
                    detail: 'Proposto por '.($a->creator?->name ?? '—'), key: "approval-{$a->id}");
            }
        }

        if (LegalEscalationService::isLegalUser($user)) {
            foreach ($this->legal($until, $viaDebt) as $l) {
                $push('legal', ...$l);
            }
        }

        if (PaymentService::isFinance($user)) {
            $payments = Payment::query()->where('status', Payment::STATUS_REPORTED)->where($viaDebt)->with('debt.guardian')->oldest()->get();
            foreach ($payments as $p) {
                $push('payments', 'Pagamento', 'Conferir pagamento de '.Money::brl($p->amount_cents).' (recebido por '.mb_strtolower(Payment::RECEIVERS[$p->received_by] ?? '').')',
                    $p->debt, route('app.payments'), detail: 'Pago em '.$p->paid_on->format('d/m/Y'), key: "payment-{$p->id}");
            }
        }

        // Dated items first by date (overdue on top); undated ones (decisions, checks) after.
        return $items->sort(fn (array $a, array $b) => [$a['due'] === null, $a['due']?->getTimestamp() ?? 0] <=> [$b['due'] === null, $b['due']?->getTimestamp() ?? 0])->values();
    }

    /**
     * Legal reviews waiting for a decision, approved steps not yet executed,
     * and notice / court deadlines within the horizon.
     *
     * @return list<array<string, mixed>> arguments for $push after the type
     */
    private function legal(CarbonImmutable $until, \Closure $viaDebt): array
    {
        $caseUrl = fn (Debt $debt, string $tab): string => route('app.debts.show', ['debt' => $debt, 'aba' => $tab]);
        $rows = [];

        foreach (SerasaRecord::query()->whereIn('status', [SerasaRecord::STATUS_PENDING_REVIEW, SerasaRecord::STATUS_APPROVED])->where($viaDebt)->with('debt.guardian')->oldest()->get() as $s) {
            $pending = $s->status === SerasaRecord::STATUS_PENDING_REVIEW;
            $rows[] = ['label' => 'Serasa', 'title' => $pending ? 'Decidir pedido de negativação' : 'Registrar inclusão no Serasa', 'debt' => $s->debt, 'url' => $caseUrl($s->debt, 'serasa'), 'key' => "serasa-{$s->id}"];
        }

        $judicial = JudicialCase::query()->whereIn('stage', [JudicialCase::STAGE_REVIEW, JudicialCase::STAGE_FILING_APPROVED])->where($viaDebt)->with('debt.guardian')->oldest()->get();
        foreach ($judicial as $c) {
            $rows[] = ['label' => 'Judicial', 'title' => $c->stage === JudicialCase::STAGE_REVIEW ? 'Decidir análise judicial' : 'Registrar ajuizamento', 'debt' => $c->debt, 'url' => route('app.legal.cases.show', $c), 'key' => "judicial-{$c->id}"];
        }

        $notices = ExtrajudicialNotice::query()->awaitingResponse()->whereDate('response_deadline', '<=', $until->toDateString())->where($viaDebt)->with('debt.guardian')->get();
        foreach ($notices as $n) {
            $rows[] = ['label' => 'Notificação', 'title' => 'Prazo de resposta da notificação', 'debt' => $n->debt, 'url' => $caseUrl($n->debt, 'notificacoes'), 'due' => $n->response_deadline, 'key' => "notice-{$n->id}"];
        }

        $events = JudicialCaseEvent::query()->pendingUntil($until)->whereHas('judicialCase', $viaDebt)->with('judicialCase.debt.guardian')->get();
        foreach ($events as $e) {
            $rows[] = ['label' => JudicialCaseEvent::TYPES[$e->type] ?? 'Prazo', 'title' => $e->title, 'debt' => $e->judicialCase->debt, 'url' => route('app.legal.cases.show', $e->judicialCase), 'due' => $e->occurs_at, 'key' => "event-{$e->id}"];
        }

        return $rows;
    }
}
