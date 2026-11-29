<?php

declare(strict_types=1);

namespace App\Policies\Concerns;

use App\Models\User;
use App\Services\PaymentReconciliationService;

/**
 * Finance-only screens over records that change exclusively through domain
 * services (decisions, ledger, invoices): never created, edited or deleted
 * through generic CRUD.
 */
trait FinanceReadOnly
{
    public function viewAny(User $user): bool
    {
        return $this->isFinance($user);
    }

    public function view(User $user, mixed $record = null): bool
    {
        return $this->isFinance($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, mixed $record = null): bool
    {
        return false;
    }

    public function delete(User $user, mixed $record = null): bool
    {
        return false;
    }

    protected function isFinance(User $user): bool
    {
        return ! $user->isSchoolScoped() && $user->hasAnyRole(PaymentReconciliationService::FINANCE_ROLES);
    }
}
