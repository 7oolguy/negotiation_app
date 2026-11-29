<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Agreement;
use App\Models\User;

/**
 * Agreements are visible to school users of the debt's school (read-only
 * tracking); every write goes through AgreementService, which enforces the
 * operator/approver rules. Acceptance evidence holds guardian personal data,
 * so only the operations team may download it.
 */
class AgreementPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Agreement $agreement): bool
    {
        return $user->canAccessSchoolId((int) $agreement->debt?->school_id);
    }

    public function create(User $user): bool
    {
        return ! $user->isSchoolScoped();
    }

    public function update(User $user, Agreement $agreement): bool
    {
        return false; // terms are immutable; use the service transitions
    }

    public function delete(User $user, Agreement $agreement): bool
    {
        return false; // financial records are closed (cancelled/broken), never deleted
    }

    public function downloadEvidence(User $user, Agreement $agreement): bool
    {
        return ! $user->isSchoolScoped() && $this->view($user, $agreement);
    }
}
