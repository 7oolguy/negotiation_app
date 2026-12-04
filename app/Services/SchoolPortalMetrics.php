<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\Debt;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Figures for the school portal, always limited to the user's schools.
 * Distinguishes the three values schools care about: what is still open,
 * what is under agreement, and what was actually received (confirmed money).
 */
class SchoolPortalMetrics
{
    /**
     * @return array{open_cents: int, agreement_open_cents: int, recovered_cents: int, recovered_month_cents: int, debts_in_collection: int, active_agreements: int}
     */
    public function for(User $user): array
    {
        $schoolIds = $user->schools()->pluck('schools.id')->all();

        $debts = fn () => DB::table('debts')->whereIn('school_id', $schoolIds)->whereNull('deleted_at');

        // Open balance of original installments, plus debts imported without installments.
        $installmentsOpen = (int) DB::table('debt_installments')
            ->join('debts', 'debts.id', '=', 'debt_installments.debt_id')
            ->whereIn('debts.school_id', $schoolIds)->whereNull('debts.deleted_at')
            ->whereIn('debts.situation', [Debt::SITUATION_OPEN, Debt::SITUATION_SUSPENDED])
            ->sum(DB::raw('debt_installments.principal_cents + debt_installments.interest_cents + debt_installments.fine_cents + debt_installments.correction_cents - debt_installments.paid_cents'));

        $noInstallments = $debts()->whereIn('situation', [Debt::SITUATION_OPEN, Debt::SITUATION_SUSPENDED])->whereNotExists(
            fn ($q) => $q->from('debt_installments')->whereColumn('debt_installments.debt_id', 'debts.id')
        );
        $noInstallmentsTotal = (int) (clone $noInstallments)->sum(DB::raw('principal_cents + interest_cents + fine_cents + correction_cents'));
        $noInstallmentsPaid = (int) DB::table('payment_allocations')
            ->whereIn('debt_id', (clone $noInstallments)->select('id'))
            ->whereNull('debt_installment_id')->whereNull('agreement_installment_id')
            ->sum('amount_cents');

        // Remaining on agreements in force (signed agreements and approved promises).
        $activeAgreements = DB::table('agreements')
            ->join('debts', 'debts.id', '=', 'agreements.debt_id')
            ->whereIn('debts.school_id', $schoolIds)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('agreements.kind', Agreement::KIND_AGREEMENT)->where('agreements.status', Agreement::STATUS_SIGNED))
                ->orWhere(fn ($q) => $q->where('agreements.kind', Agreement::KIND_PROMISE)->where('agreements.status', Agreement::STATUS_APPROVED)));

        $agreementOpen = (int) DB::table('agreement_installments')
            ->whereIn('agreement_id', (clone $activeAgreements)->select('agreements.id'))
            ->whereIn('status', ['open', 'partial'])
            ->sum(DB::raw('amount_cents - paid_cents'));

        // Confirmed money only; refunds are negative rows, so the sum is net.
        $recovered = fn () => DB::table('payment_allocations')
            ->join('debts', 'debts.id', '=', 'payment_allocations.debt_id')
            ->whereIn('debts.school_id', $schoolIds);

        return [
            'open_cents' => max(0, $installmentsOpen + $noInstallmentsTotal - $noInstallmentsPaid),
            'agreement_open_cents' => $agreementOpen,
            'recovered_cents' => (int) $recovered()->sum('payment_allocations.amount_cents'),
            'recovered_month_cents' => (int) $recovered()->where('payment_allocations.created_at', '>=', now()->startOfMonth())->sum('payment_allocations.amount_cents'),
            'debts_in_collection' => $debts()->whereIn('situation', [Debt::SITUATION_OPEN, Debt::SITUATION_SUSPENDED])->count(),
            'active_agreements' => (clone $activeAgreements)->count(),
        ];
    }
}
