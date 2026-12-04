<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Monthly statement (prestação de contas) for one school.
 *
 * Keeps apart the values the business asked never to mix:
 * - negotiated: agreements signed / promises approved in the month;
 * - received: confirmed money applied to the school's debts, net of refunds,
 *   split by who holds it. Money the office received must be transferred to
 *   the school; money the school received stays with it.
 */
class SchoolStatementService
{
    /**
     * @return array{
     *   school_id: int, period_start: CarbonImmutable, period_end: CarbonImmutable,
     *   negotiated_cents: int,
     *   received_school_cents: int, received_office_cents: int, received_cents: int,
     *   receipts: Collection<int, object>
     * }
     */
    public function forMonth(int $schoolId, CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();
        $end = $month->endOfMonth();
        $between = [$start->toDateTimeString(), $end->endOfDay()->toDateTimeString()];

        // Signed formal agreements count when signed; promises when approved (they are never signed).
        $negotiated = (int) DB::table('agreements')
            ->join('debts', 'debts.id', '=', 'agreements.debt_id')
            ->where('debts.school_id', $schoolId)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('agreements.kind', Agreement::KIND_AGREEMENT)->whereNotNull('agreements.accepted_at')->whereBetween('agreements.accepted_at', $between))
                ->orWhere(fn ($q) => $q->where('agreements.kind', Agreement::KIND_PROMISE)->whereBetween('agreements.created_at', $between)
                    ->whereNotIn('agreements.status', [Agreement::STATUS_PENDING_APPROVAL, Agreement::STATUS_REJECTED])))
            ->sum('agreements.negotiated_total_cents');

        // One row per allocation, dated by the payment date; refunds are negative rows.
        $receipts = DB::table('payment_allocations')
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->join('debts', 'debts.id', '=', 'payment_allocations.debt_id')
            ->leftJoin('students', 'students.id', '=', 'debts.student_id')
            ->where('debts.school_id', $schoolId)
            ->whereBetween('payments.paid_on', [$start->toDateString(), $end->toDateString()])
            ->orderBy('payments.paid_on')
            ->orderBy('payment_allocations.id')
            ->get([
                'payments.paid_on',
                'payments.received_by',
                DB::raw('payment_allocations.reverses_allocation_id is not null as is_refund'),
                'payment_allocations.debt_id',
                'debts.external_reference',
                'students.name as student_name',
                'payment_allocations.amount_cents',
            ]);

        $school = (int) $receipts->where('received_by', Payment::RECEIVED_BY_SCHOOL)->sum('amount_cents');
        $office = (int) $receipts->where('received_by', Payment::RECEIVED_BY_OFFICE)->sum('amount_cents');

        return [
            'school_id' => $schoolId,
            'period_start' => $start,
            'period_end' => $end,
            'negotiated_cents' => $negotiated,
            'received_school_cents' => $school,
            'received_office_cents' => $office,
            'received_cents' => $school + $office,
            'receipts' => $receipts,
        ];
    }
}
