<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\ContractVersion;
use App\Models\Debt;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\School;
use App\Models\Statement;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prestação de contas (flowchart module 10) for one school and month.
 *
 * The school keeps every recovered centavo. What it owes the office is:
 *   fees    = rate x confirmed money received in the month (net of refunds),
 *             where the rate is the contract's administrative rate, or its
 *             judicial rate when the case was in the judicial stage;
 *   + the expenses it authorized in the month.
 * Negotiated amounts are shown apart: they are not money.
 *
 * Nothing is guessed (BOMTRATO_AGENT_CONTEXT §3.4): a receipt whose fee rule
 * is missing or unsupported has no fee, the reason is listed, and the month
 * cannot be closed until the contract is completed. Closed months are frozen.
 */
class SchoolStatementService
{
    public function __construct(private readonly ContractVersioningService $contracts) {}

    /**
     * @return array{
     *   school_id: int, period_start: CarbonImmutable, period_end: CarbonImmutable, statement: ?Statement,
     *   negotiated_cents: int, received_cents: int, fee_cents: int, expenses_cents: int, total_due_cents: int,
     *   fee_complete: bool, receipts: Collection<int, array<string, mixed>>, expenses: Collection<int, Expense>
     * }
     */
    public function forMonth(int $schoolId, CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();
        $end = $month->endOfMonth();
        $statement = Statement::where('school_id', $schoolId)->whereDate('period_start', $start->toDateString())->first();

        if ($statement !== null) {
            // Closed: exactly what was agreed at closing, even if contracts or payments changed later.
            return [
                'school_id' => $schoolId, 'period_start' => $start, 'period_end' => $end, 'statement' => $statement,
                'negotiated_cents' => $statement->negotiated_cents, 'received_cents' => $statement->received_cents,
                'fee_cents' => $statement->fee_cents, 'expenses_cents' => $statement->expenses_cents,
                'total_due_cents' => $statement->total_due_cents, 'fee_complete' => true,
                'receipts' => collect($statement->lines), 'expenses' => $statement->expenses()->withTrashed()->get(),
            ];
        }

        $receipts = $this->receipts($schoolId, $start, $end);
        $expenses = Expense::where('school_id', $schoolId)->whereBetween('incurred_on', [$start->toDateString(), $end->toDateString()])->with('debt.student')->orderBy('incurred_on')->get();
        $fee = (int) $receipts->sum('fee_cents');
        $expensesCents = (int) $expenses->sum('amount_cents');

        return [
            'school_id' => $schoolId, 'period_start' => $start, 'period_end' => $end, 'statement' => null,
            'negotiated_cents' => $this->negotiated($schoolId, $start, $end),
            'received_cents' => (int) $receipts->sum('amount_cents'),
            'fee_cents' => $fee,
            'expenses_cents' => $expensesCents,
            'total_due_cents' => $fee + $expensesCents,
            'fee_complete' => $receipts->every(fn (array $r) => $r['fee_cents'] !== null),
            'receipts' => $receipts,
            'expenses' => $expenses,
        ];
    }

    /** Freeze a month: totals, receipt lines and expenses. Refused while any fee is undefined. */
    public function close(School $school, CarbonImmutable $month, User $actor): Statement
    {
        $this->assertFinance($actor);

        $start = $month->startOfMonth();
        if ($start->greaterThan(CarbonImmutable::today()->startOfMonth()->subMonthNoOverflow())) {
            throw new DomainException('Só é possível fechar meses já encerrados.');
        }

        $s = $this->forMonth((int) $school->getKey(), $start);
        if ($s['statement'] !== null) {
            return $s['statement'];
        }
        if (! $s['fee_complete']) {
            throw new DomainException('Há recebimentos sem regra de honorários definida no contrato. Complete o contrato antes de fechar o mês.');
        }

        try {
            return DB::transaction(function () use ($school, $start, $s, $actor): Statement {
                $statement = Statement::create([
                    'school_id' => $school->getKey(),
                    'period_start' => $start->toDateString(),
                    'received_cents' => $s['received_cents'],
                    'negotiated_cents' => $s['negotiated_cents'],
                    'fee_cents' => $s['fee_cents'],
                    'expenses_cents' => $s['expenses_cents'],
                    'total_due_cents' => $s['total_due_cents'],
                    'lines' => $s['receipts']->all(),
                    'closed_by' => $actor->getKey(),
                    'closed_at' => now(),
                ]);
                Expense::whereKey($s['expenses']->modelKeys())->update(['statement_id' => $statement->getKey()]);

                AuditLogger::log(event: 'statement_closed', auditable: $statement,
                    newValues: ['total_due_cents' => $statement->total_due_cents], metadata: ['actor_id' => $actor->getKey()]);

                return $statement;
            });
        } catch (UniqueConstraintViolationException) {
            // Another closing of the same month won: return it.
            return Statement::where('school_id', $school->getKey())->whereDate('period_start', $start->toDateString())->firstOrFail();
        }
    }

    /** @param array{description: string, amount_cents: int, incurred_on: string, authorization: string, debt_id?: ?int, evidence_path?: ?string, evidence_original_name?: ?string} $data */
    public function addExpense(School $school, array $data, User $actor): Expense
    {
        $this->assertCanRecordExpenses($actor);

        if (($data['amount_cents'] ?? 0) <= 0) {
            throw new DomainException('Informe um valor positivo.');
        }
        if (blank($data['description'] ?? null) || blank($data['authorization'] ?? null)) {
            throw new DomainException('Informe a despesa e quem a autorizou.');
        }
        $incurredOn = CarbonImmutable::parse($data['incurred_on']);
        if ($incurredOn->isFuture()) {
            throw new DomainException('A data da despesa não pode estar no futuro.');
        }
        $this->assertMonthOpen((int) $school->getKey(), $incurredOn);
        if (($data['debt_id'] ?? null) && ! Debt::whereKey($data['debt_id'])->where('school_id', $school->getKey())->exists()) {
            throw new DomainException('O caso informado não é desta escola.');
        }

        return Expense::create([...$data, 'school_id' => $school->getKey(), 'incurred_on' => $incurredOn->toDateString(), 'created_by' => $actor->getKey()]);
    }

    /** Remove an expense recorded by mistake, while its month is still open (soft delete, audited). */
    public function removeExpense(Expense $expense, User $actor): void
    {
        $this->assertCanRecordExpenses($actor);
        $this->assertMonthOpen((int) $expense->school_id, CarbonImmutable::parse($expense->incurred_on));

        $expense->delete();
    }

    /**
     * One row per payment allocation of the school's debts: payments on their
     * payment date, refunds (negative rows) on the day they were refunded.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function receipts(int $schoolId, CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        $rows = DB::table('payment_allocations')
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->join('debts', 'debts.id', '=', 'payment_allocations.debt_id')
            ->leftJoin('students', 'students.id', '=', 'debts.student_id')
            ->where('debts.school_id', $schoolId)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereNull('payment_allocations.reverses_allocation_id')->whereBetween('payments.paid_on', [$start->toDateString(), $end->toDateString()]))
                ->orWhere(fn ($q) => $q->whereNotNull('payment_allocations.reverses_allocation_id')->whereBetween('payment_allocations.created_at', [$start->toDateTimeString(), $end->endOfDay()->toDateTimeString()])))
            ->orderBy('payment_allocations.id')
            ->get([
                'payment_allocations.id', 'payment_allocations.amount_cents', 'payment_allocations.reverses_allocation_id', 'payment_allocations.created_at',
                'payments.paid_on', 'payments.paid_via', 'payments.case_stage', 'payment_allocations.debt_id',
                'debts.external_reference', 'students.name as student_name',
            ]);

        $school = School::findOrFail($schoolId);
        $versions = []; // per payment date: a contract may change during the month

        return $rows->map(function (object $r) use ($school, &$versions): array {
            $isRefund = $r->reverses_allocation_id !== null;
            // Refunds use the same rule as the payment they reverse, so they cancel its fee exactly.
            $version = $versions[$r->paid_on] ??= $this->contracts->resolveForSchool($school, CarbonImmutable::parse($r->paid_on)) ?? false;
            [$rate, $fee, $note] = $this->fee((int) $r->amount_cents, $r->paid_via, $r->case_stage, $version ?: null);

            return [
                'date' => $isRefund ? CarbonImmutable::parse($r->created_at)->toDateString() : CarbonImmutable::parse($r->paid_on)->toDateString(),
                'student_name' => $r->student_name,
                'external_reference' => $r->external_reference,
                'paid_via' => $r->paid_via,
                'is_refund' => $isRefund,
                'case_stage' => $r->case_stage,
                'amount_cents' => (int) $r->amount_cents,
                'rate_bps' => $rate,
                'fee_cents' => $fee,
                'fee_note' => $note,
            ];
        })->sortBy('date')->values();
    }

    /**
     * Fee for one receipt under the contract version in effect.
     *
     * @return array{0: ?int, 1: ?int, 2: ?string} rate (bps), fee (cents, null when undefined), reason
     */
    private function fee(int $amountCents, string $paidVia, ?string $stage, ?ContractVersion $version): array
    {
        if ($version === null) {
            return [null, null, 'Escola sem contrato vigente na data do pagamento.'];
        }
        if ($version->rate_type !== 'percentage') {
            return [null, null, 'Regra de honorários não definida (só honorários percentuais são calculados).'];
        }
        $components = $version->eligible_components ?? [];
        if ($components !== [] && array_diff(['principal', 'interest', 'fine', 'correction'], $components) !== []) {
            return [null, null, 'O contrato limita a base a partes da dívida: regra ainda não suportada.'];
        }
        if ($paidVia === Payment::VIA_SCHOOL && ! $version->fee_on_direct_payments) {
            return [0, 0, 'Pago direto na escola: sem honorários por contrato.'];
        }

        $judicial = $stage === Debt::STAGE_JUDICIAL;
        $rate = $judicial ? $version->judicial_rate_bps : $version->rate_bps;
        if ($rate === null) {
            return [null, null, $judicial ? 'Contrato sem taxa de honorários para a etapa judicial.' : 'Contrato sem taxa de honorários.'];
        }

        // Half-up rounding on the absolute value, so a refund cancels its payment's fee exactly.
        $fee = intdiv(abs($amountCents) * $rate + 5000, 10000);

        return [$rate, $amountCents < 0 ? -$fee : $fee, null];
    }

    private function negotiated(int $schoolId, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $between = [$start->toDateTimeString(), $end->endOfDay()->toDateTimeString()];

        // Signed formal agreements count when signed; promises when approved (they are never signed).
        return (int) DB::table('agreements')
            ->join('debts', 'debts.id', '=', 'agreements.debt_id')
            ->where('debts.school_id', $schoolId)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('agreements.kind', Agreement::KIND_AGREEMENT)->whereNotNull('agreements.accepted_at')->whereBetween('agreements.accepted_at', $between))
                ->orWhere(fn ($q) => $q->where('agreements.kind', Agreement::KIND_PROMISE)->whereBetween('agreements.created_at', $between)
                    ->whereNotIn('agreements.status', [Agreement::STATUS_PENDING_APPROVAL, Agreement::STATUS_REJECTED])))
            ->sum('agreements.negotiated_total_cents');
    }

    private function assertMonthOpen(int $schoolId, CarbonImmutable $date): void
    {
        if (Statement::where('school_id', $schoolId)->whereDate('period_start', $date->startOfMonth()->toDateString())->exists()) {
            throw new DomainException('A prestação de contas deste mês já foi fechada.');
        }
    }

    private function assertFinance(User $actor): void
    {
        if (! PaymentService::isFinance($actor)) {
            throw new DomainException('Somente o financeiro pode fechar a prestação de contas.');
        }
    }

    /** Finance and the legal team (court costs) record expenses. */
    private function assertCanRecordExpenses(User $actor): void
    {
        if (! PaymentService::isFinance($actor) && ! LegalEscalationService::isLegalUser($actor)) {
            throw new DomainException('Somente o financeiro ou o jurídico registram despesas.');
        }
    }
}
