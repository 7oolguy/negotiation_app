<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SchoolPaymentAccount;
use App\Models\User;
use App\Services\PaymentReconciliationService;

/** Beneficiary accounts are managed by finance/managers only; never deleted (charges reference them). */
class SchoolPaymentAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isFinance($user);
    }

    public function view(User $user, SchoolPaymentAccount $account): bool
    {
        return $this->isFinance($user);
    }

    public function create(User $user): bool
    {
        return $this->isFinance($user);
    }

    public function update(User $user, SchoolPaymentAccount $account): bool
    {
        return $this->isFinance($user);
    }

    public function delete(User $user, SchoolPaymentAccount $account): bool
    {
        return false;
    }

    private function isFinance(User $user): bool
    {
        return ! $user->isSchoolScoped() && $user->hasAnyRole(PaymentReconciliationService::FINANCE_ROLES);
    }
}
