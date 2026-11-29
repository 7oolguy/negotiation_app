<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ExternalPaymentReport;
use App\Models\User;
use App\Services\PaymentReconciliationService;

/** Review queue is finance-only; reports are created from the debt page and never edited or deleted. */
class ExternalPaymentReportPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isFinance($user);
    }

    public function view(User $user, ExternalPaymentReport $report): bool
    {
        return $this->isFinance($user);
    }

    public function create(User $user): bool
    {
        return false; // created via PaymentReconciliationService (portal or /app case page "Informar pagamento externo")
    }

    public function update(User $user, ExternalPaymentReport $report): bool
    {
        return false;
    }

    public function delete(User $user, ExternalPaymentReport $report): bool
    {
        return false;
    }

    public function downloadEvidence(User $user, ExternalPaymentReport $report): bool
    {
        return $this->isFinance($user) || (int) $report->reported_by === (int) $user->getKey();
    }

    private function isFinance(User $user): bool
    {
        return ! $user->isSchoolScoped() && $user->hasAnyRole(PaymentReconciliationService::FINANCE_ROLES);
    }
}
