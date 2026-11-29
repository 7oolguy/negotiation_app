<?php

namespace App\Services;

use App\Models\CollectionAction;
use App\Models\Debt;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Operational / productivity figures for managers (Phase 10).
 *
 * These are operational views, not commission math: "recovered" here is
 * confirmed money net of refunds (payment_allocations), regardless of the
 * attribution decision. Commission stays in the ledger (Phase 8).
 *
 * Period bounds are inclusive dates; null school = every school.
 */
class ManagerReportService
{
    /** Aging buckets: key => [label, min days overdue|null, max days overdue|null] (inclusive). */
    public const AGING_BUCKETS = [
        'not_due' => ['A vencer', null, -1],
        '0_30' => ['0–30 dias', 0, 30],
        '31_60' => ['31–60 dias', 31, 60],
        '61_90' => ['61–90 dias', 61, 90],
        '91_180' => ['91–180 dias', 91, 180],
        '181_365' => ['181–365 dias', 181, 365],
        'over_365' => ['Mais de 365 dias', 366, null],
    ];

    /**
     * Collection actions per channel in the period. "Promessas" counts actions
     * whose outcome was a promise to pay; it is not a commitment to any amount.
     *
     * @return list<array{channel: string, label: string, actions: int, debts: int, contacted: int, promises: int}>
     */
    public function byChannel(CarbonImmutable $from, CarbonImmutable $to, ?int $schoolId = null): array
    {
        $rows = DB::table('collection_actions')
            ->join('debts', 'debts.id', '=', 'collection_actions.debt_id')
            ->whereNull('collection_actions.deleted_at')
            ->whereNull('debts.deleted_at')
            ->when($schoolId, fn (Builder $q) => $q->where('debts.school_id', $schoolId))
            ->where('collection_actions.acted_at', '>=', $from->startOfDay())
            ->where('collection_actions.acted_at', '<', $to->addDay()->startOfDay())
            ->groupBy('collection_actions.channel')
            ->selectRaw('collection_actions.channel as channel')
            ->selectRaw('count(*) as actions')
            ->selectRaw('count(distinct collection_actions.debt_id) as debts')
            ->selectRaw("sum(case when collection_actions.outcome in ('contacted', 'promise_to_pay', 'negotiating', 'disputed', 'reported_paid', 'refused') then 1 else 0 end) as contacted")
            ->selectRaw("sum(case when collection_actions.outcome = 'promise_to_pay' then 1 else 0 end) as promises")
            ->orderByDesc('actions')
            ->get();

        return $rows->map(fn ($r): array => [
            'channel' => $r->channel,
            'label' => CollectionAction::CHANNELS[$r->channel] ?? $r->channel,
            'actions' => (int) $r->actions,
            'debts' => (int) $r->debts,
            'contacted' => (int) $r->contacted,
            'promises' => (int) $r->promises,
        ])->all();
    }

    /**
     * Recovery per school: portfolio face value, recovered in the period and
     * all time, and the all-time recovery rate (recovered / portfolio).
     *
     * @return list<array{school_id: int, school: string, debts: int, portfolio_cents: int, recovered_period_cents: int, recovered_total_cents: int, rate_bps: int|null}>
     */
    public function recoveryBySchool(CarbonImmutable $from, CarbonImmutable $to, ?int $schoolId = null): array
    {
        $portfolio = DB::table('debts')
            ->join('schools', 'schools.id', '=', 'debts.school_id')
            ->whereNull('debts.deleted_at')
            ->when($schoolId, fn (Builder $q) => $q->where('debts.school_id', $schoolId))
            ->groupBy('debts.school_id', 'schools.name')
            ->selectRaw('debts.school_id as school_id, schools.name as school, count(*) as debts')
            ->selectRaw('sum(debts.principal_cents + debts.interest_cents + debts.fine_cents + debts.correction_cents) as portfolio_cents')
            ->orderBy('schools.name')
            ->get();

        // Net of refunds: refunds are negative allocation rows.
        $recovered = fn () => DB::table('payment_allocations')
            ->join('debts', 'debts.id', '=', 'payment_allocations.debt_id')
            ->whereNull('debts.deleted_at')
            ->when($schoolId, fn (Builder $q) => $q->where('debts.school_id', $schoolId))
            ->groupBy('debts.school_id')
            ->selectRaw('debts.school_id as school_id, sum(payment_allocations.amount_cents) as cents');

        $total = $recovered()->pluck('cents', 'school_id');
        $period = $recovered()
            ->where('payment_allocations.created_at', '>=', $from->startOfDay())
            ->where('payment_allocations.created_at', '<', $to->addDay()->startOfDay())
            ->pluck('cents', 'school_id');

        return $portfolio->map(function ($r) use ($total, $period): array {
            $portfolioCents = (int) $r->portfolio_cents;
            $recoveredTotal = (int) ($total[$r->school_id] ?? 0);

            return [
                'school_id' => (int) $r->school_id,
                'school' => $r->school,
                'debts' => (int) $r->debts,
                'portfolio_cents' => $portfolioCents,
                'recovered_period_cents' => (int) ($period[$r->school_id] ?? 0),
                'recovered_total_cents' => $recoveredTotal,
                // Basis points keep the rate integer; null when there is nothing to recover.
                'rate_bps' => $portfolioCents > 0 ? intdiv($recoveredTotal * 10000, $portfolioCents) : null,
            ];
        })->all();
    }

    /**
     * Collector productivity. Money is credited to the collector whose
     * assignment was active when the allocation was posted (operational view,
     * independent of commission attribution).
     *
     * @return list<array{user_id: int, name: string, active_cases: int, actions: int, debts_touched: int, promises: int, recovered_period_cents: int}>
     */
    public function byCollector(CarbonImmutable $from, CarbonImmutable $to, ?int $schoolId = null): array
    {
        $start = $from->startOfDay();
        $end = $to->addDay()->startOfDay();

        $actions = DB::table('collection_actions')
            ->join('debts', 'debts.id', '=', 'collection_actions.debt_id')
            ->whereNull('collection_actions.deleted_at')
            ->whereNull('debts.deleted_at')
            ->whereNotNull('collection_actions.user_id')
            // System entries are generated, not work done by a person.
            ->where('collection_actions.channel', '!=', CollectionAction::CHANNEL_SYSTEM)
            ->when($schoolId, fn (Builder $q) => $q->where('debts.school_id', $schoolId))
            ->where('collection_actions.acted_at', '>=', $start)
            ->where('collection_actions.acted_at', '<', $end)
            ->groupBy('collection_actions.user_id')
            ->selectRaw('collection_actions.user_id as user_id, count(*) as actions, count(distinct collection_actions.debt_id) as debts_touched')
            ->selectRaw("sum(case when collection_actions.outcome = 'promise_to_pay' then 1 else 0 end) as promises")
            ->get()->keyBy('user_id');

        $activeCases = DB::table('debt_assignments')
            ->join('debts', 'debts.id', '=', 'debt_assignments.debt_id')
            ->whereNull('debt_assignments.ended_at')
            ->whereNull('debts.deleted_at')
            ->whereNotIn('debts.status', [Debt::STATUS_SETTLED, Debt::STATUS_WRITTEN_OFF])
            ->when($schoolId, fn (Builder $q) => $q->where('debts.school_id', $schoolId))
            ->groupBy('debt_assignments.collector_id')
            ->selectRaw('debt_assignments.collector_id as user_id, count(*) as cases')
            ->pluck('cases', 'user_id');

        $recovered = DB::table('payment_allocations')
            ->join('debts', 'debts.id', '=', 'payment_allocations.debt_id')
            ->join('debt_assignments', function ($join): void {
                $join->on('debt_assignments.debt_id', '=', 'payment_allocations.debt_id')
                    ->whereColumn('debt_assignments.assigned_at', '<=', 'payment_allocations.created_at')
                    ->where(fn ($q) => $q->whereNull('debt_assignments.ended_at')
                        ->orWhereColumn('debt_assignments.ended_at', '>', 'payment_allocations.created_at'));
            })
            ->whereNull('debts.deleted_at')
            ->when($schoolId, fn (Builder $q) => $q->where('debts.school_id', $schoolId))
            ->where('payment_allocations.created_at', '>=', $start)
            ->where('payment_allocations.created_at', '<', $end)
            ->groupBy('debt_assignments.collector_id')
            ->selectRaw('debt_assignments.collector_id as user_id, sum(payment_allocations.amount_cents) as cents')
            ->pluck('cents', 'user_id');

        $userIds = collect($actions->keys())->merge($activeCases->keys())->merge($recovered->keys())->unique();
        $names = DB::table('users')->whereIn('id', $userIds)->pluck('name', 'id');

        return $userIds
            ->map(fn ($id): array => [
                'user_id' => (int) $id,
                'name' => $names[$id] ?? "Usuário #{$id}",
                'active_cases' => (int) ($activeCases[$id] ?? 0),
                'actions' => (int) ($actions[$id]->actions ?? 0),
                'debts_touched' => (int) ($actions[$id]->debts_touched ?? 0),
                'promises' => (int) ($actions[$id]->promises ?? 0),
                'recovered_period_cents' => (int) ($recovered[$id] ?? 0),
            ])
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * Aging of the open balance of original installments (open/partial) on
     * debts still in collection, by days past due as of $asOf. Debts imported
     * without installments have no due date and are reported separately.
     *
     * @return array{buckets: list<array{key: string, label: string, installments: int, open_cents: int}>, no_due_date: array{debts: int, open_cents: int}, total_cents: int}
     */
    public function aging(CarbonImmutable $asOf, ?int $schoolId = null): array
    {
        $closed = [Debt::STATUS_SETTLED, Debt::STATUS_WRITTEN_OFF];

        // Grouped by due date in SQL, bucketed in PHP: keeps the date math DB-agnostic.
        $byDueDate = DB::table('debt_installments')
            ->join('debts', 'debts.id', '=', 'debt_installments.debt_id')
            ->whereNull('debts.deleted_at')
            ->whereNotIn('debts.status', $closed)
            ->whereIn('debt_installments.status', ['open', 'partial'])
            ->when($schoolId, fn (Builder $q) => $q->where('debts.school_id', $schoolId))
            ->groupBy('debt_installments.due_date')
            ->selectRaw('debt_installments.due_date as due_date, count(*) as installments')
            ->selectRaw('sum(debt_installments.principal_cents + debt_installments.interest_cents + debt_installments.fine_cents + debt_installments.correction_cents - debt_installments.paid_cents) as open_cents')
            ->get();

        $buckets = collect(self::AGING_BUCKETS)->map(fn (array $b, string $key): array => [
            'key' => $key, 'label' => $b[0], 'installments' => 0, 'open_cents' => 0,
        ]);

        foreach ($byDueDate as $row) {
            $daysOverdue = (int) CarbonImmutable::parse($row->due_date)->startOfDay()->diffInDays($asOf->startOfDay(), false);
            $key = $this->bucketFor($daysOverdue);
            $bucket = $buckets[$key];
            $bucket['installments'] += (int) $row->installments;
            $bucket['open_cents'] += max(0, (int) $row->open_cents);
            $buckets[$key] = $bucket;
        }

        // Debts without installments: face value minus payments posted against the total.
        $noInstallments = DB::table('debts')
            ->whereNull('debts.deleted_at')
            ->whereNotIn('debts.status', $closed)
            ->when($schoolId, fn (Builder $q) => $q->where('debts.school_id', $schoolId))
            ->whereNotExists(fn ($q) => $q->from('debt_installments')->whereColumn('debt_installments.debt_id', 'debts.id'));
        $noInstallmentsTotal = (int) (clone $noInstallments)->sum(DB::raw('principal_cents + interest_cents + fine_cents + correction_cents'));
        $noInstallmentsPaid = (int) DB::table('payment_allocations')
            ->whereIn('debt_id', (clone $noInstallments)->select('debts.id'))
            ->whereNull('debt_installment_id')->whereNull('agreement_installment_id')
            ->sum('amount_cents');
        $noDueDate = [
            'debts' => (clone $noInstallments)->count(),
            'open_cents' => max(0, $noInstallmentsTotal - $noInstallmentsPaid),
        ];

        return [
            'buckets' => $buckets->values()->all(),
            'no_due_date' => $noDueDate,
            'total_cents' => (int) $buckets->sum('open_cents') + $noDueDate['open_cents'],
        ];
    }

    private function bucketFor(int $daysOverdue): string
    {
        foreach (self::AGING_BUCKETS as $key => [, $min, $max]) {
            if (($min === null || $daysOverdue >= $min) && ($max === null || $daysOverdue <= $max)) {
                return $key;
            }
        }

        return 'over_365';
    }
}
