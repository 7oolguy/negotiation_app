<?php

namespace App\Services;

use App\Models\CommissionDispute;
use App\Models\CommissionEntry;
use App\Models\CommissionInvoice;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Monthly commission invoice per school.
 *
 * - Safe to retry: (school, period_start) is unique, so a second run returns
 *   the existing invoice instead of creating another.
 * - No double invoicing: an entry can sit on one invoice line only (unique).
 * - Disputed commissions (and their reversals) are held until resolved and
 *   then picked up by the next closing; reversals of already-invoiced
 *   commissions land on the next invoice as credits.
 */
class MonthlyClosingService
{
    public function close(School $school, CarbonImmutable $month, User $actor): ?CommissionInvoice
    {
        if ($actor->isSchoolScoped() || ! $actor->hasAnyRole(PaymentReconciliationService::FINANCE_ROLES)) {
            throw new DomainException('Somente o financeiro pode fechar o mês.');
        }

        $start = $month->startOfMonth();
        $end = $month->endOfMonth();

        if ($end->gte(CarbonImmutable::today())) {
            throw new DomainException('Só é possível fechar meses já encerrados.');
        }

        $existing = $this->find($school, $start);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($school, $start, $end, $actor): ?CommissionInvoice {
                $entries = CommissionEntry::query()
                    ->where('school_id', $school->getKey())
                    ->where('created_at', '<=', $end->endOfDay())
                    ->whereDoesntHave('invoiceLine')
                    ->whereDoesntHave('disputes', fn (Builder $q) => $q->where('status', CommissionDispute::STATUS_OPEN))
                    // A refund reversal of a held commission waits with it.
                    ->where(fn (Builder $q) => $q
                        ->whereNull('reverses_entry_id')
                        ->orWhereDoesntHave('reversedEntry.disputes', fn (Builder $d) => $d->where('status', CommissionDispute::STATUS_OPEN)))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($entries->isEmpty()) {
                    // A concurrent closing may have taken every entry since the
                    // check above: report its invoice, not "nothing to invoice".
                    return $this->find($school, $start);
                }

                $invoice = CommissionInvoice::create([
                    'school_id' => $school->getKey(),
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                    'total_cents' => (int) $entries->sum('amount_cents'),
                    'status' => 'issued',
                    'closed_by' => $actor->getKey(),
                ]);

                foreach ($entries as $entry) {
                    $invoice->lines()->create([
                        'commission_entry_id' => $entry->getKey(),
                        'amount_cents' => $entry->amount_cents,
                    ]);
                }

                AuditLogger::log(
                    event: 'commission_month_closed',
                    auditable: $invoice,
                    newValues: ['total_cents' => $invoice->total_cents, 'lines' => $entries->count()],
                    metadata: ['actor_id' => $actor->getKey()],
                );

                return $invoice->load('lines');
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent closing won; return its invoice.
            return $this->find($school, $start);
        }
    }

    private function find(School $school, CarbonImmutable $start): ?CommissionInvoice
    {
        return CommissionInvoice::where('school_id', $school->getKey())
            ->whereDate('period_start', $start->toDateString())
            ->first();
    }
}
