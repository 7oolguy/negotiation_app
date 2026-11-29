<?php

namespace App\Http\Controllers\Concerns;

use App\Models\School;
use App\Models\User;
use App\Services\PaymentReconciliationService;

/** Statement exports: users of that school, or finance. */
trait AuthorizesSchoolStatement
{
    protected function authorizeStatement(?User $user, School $school, string $month): void
    {
        $isOwnSchool = $user instanceof User && $user->isSchoolScoped() && $user->canAccessSchoolId((int) $school->getKey());
        $isFinance = $user instanceof User && ! $user->isSchoolScoped() && $user->hasAnyRole(PaymentReconciliationService::FINANCE_ROLES);

        abort_unless($isOwnSchool || $isFinance, 403);
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month) === 1, 404);
    }
}
