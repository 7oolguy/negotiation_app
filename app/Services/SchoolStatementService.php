<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\CommissionInvoice;
use App\Models\PaymentTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Monthly statement (prestação de contas) for one school.
 *
 * Keeps the three values the business asked never to mix:
 * - charged: Pix/boleto issued in the month (an invitation to pay, not money);
 * - negotiated: agreements signed / promises approved in the month;
 * - received: confirmed money applied to the school's debts, net of refunds,
 *   split by who received it. Under Option A all money lands in the school's
 *   own accounts: via BomTrato (school's beneficiary account at the PSP) or
 *   paid directly to the school.
 */
class SchoolStatementService
{
    /**
     * @return array{
     *   school_id: int, period_start: CarbonImmutable, period_end: CarbonImmutable,
     *   charged_cents: int, negotiated_cents: int,
     *   received_platform_cents: int, received_direct_cents: int, received_cents: int,
     *   commission_invoice: ?CommissionInvoice,
     *   receipts: Collection<int, object>
     * }
     */
    public function forMonth(int $schoolId, CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();
        $end = $month->endOfMonth();
        $between = [$start->toDateTimeString(), $end->endOfDay()->toDateTimeString()];

        $charged = (int) DB::table('payment_charge_items')
            ->join('payment_charges', 'payment_charges.id', '=', 'payment_charge_items.payment_charge_id')
            ->join('debts', 'debts.id', '=', 'payment_charge_items.debt_id')
            ->where('debts.school_id', $schoolId)
            ->whereBetween('payment_charges.created_at', $between)
            ->sum('payment_charge_items.amount_cents');

        // Signed formal agreements count when signed; promises when approved (they are never signed).
        $negotiated = (int) DB::table('agreements')
            ->join('debts', 'debts.id', '=', 'agreements.debt_id')
            ->where('debts.school_id', $schoolId)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('agreements.kind', Agreement::KIND_AGREEMENT)->whereNotNull('agreements.accepted_at')->whereBetween('agreements.accepted_at', $between))
                ->orWhere(fn ($q) => $q->where('agreements.kind', Agreement::KIND_PROMISE)->whereBetween('agreements.created_at', $between)
                    ->whereNotIn('agreements.status', [Agreement::STATUS_PENDING_APPROVAL, Agreement::STATUS_REJECTED])))
            ->sum('agreements.negotiated_total_cents');

        // One row per allocation; refunds appear as negative rows on their own date.
        $receipts = DB::table('payment_allocations')
            ->join('payment_transactions', 'payment_transactions.id', '=', 'payment_allocations.payment_transaction_id')
            ->join('debts', 'debts.id', '=', 'payment_allocations.debt_id')
            ->leftJoin('students', 'students.id', '=', 'debts.student_id')
            ->where('debts.school_id', $schoolId)
            ->whereBetween('payment_transactions.paid_at', $between)
            ->orderBy('payment_transactions.paid_at')
            ->orderBy('payment_allocations.id')
            ->get([
                'payment_transactions.paid_at',
                'payment_transactions.source',
                'payment_transactions.type',
                'payment_allocations.debt_id',
                'debts.external_reference',
                'students.name as student_name',
                'payment_allocations.amount_cents',
            ]);

        $platform = (int) $receipts->where('source', PaymentTransaction::SOURCE_PLATFORM)->sum('amount_cents');
        $direct = (int) $receipts->where('source', PaymentTransaction::SOURCE_EXTERNAL)->sum('amount_cents');

        return [
            'school_id' => $schoolId,
            'period_start' => $start,
            'period_end' => $end,
            'charged_cents' => $charged,
            'negotiated_cents' => $negotiated,
            'received_platform_cents' => $platform,
            'received_direct_cents' => $direct,
            'received_cents' => $platform + $direct,
            'commission_invoice' => CommissionInvoice::where('school_id', $schoolId)->whereDate('period_start', $start->toDateString())->first(),
            'receipts' => $receipts,
        ];
    }
}
