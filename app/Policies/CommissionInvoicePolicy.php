<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\FinanceReadOnly;

class CommissionInvoicePolicy
{
    use FinanceReadOnly {
        view as financeView;
    }

    /** Finance sees every invoice; a school user sees its own schools' invoices (portal + CSV). */
    public function view(User $user, mixed $record = null): bool
    {
        if ($user->isSchoolScoped()) {
            return $record !== null && $user->canAccessSchoolId((int) $record->school_id);
        }

        return $this->financeView($user, $record);
    }
}
