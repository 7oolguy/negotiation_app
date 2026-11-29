<?php

declare(strict_types=1);

namespace App\Policies\Concerns;

use App\Models\User;
use App\Services\LegalEscalationService;

/**
 * Legal records are privileged and internal: only the legal team and
 * managers see them (never school users, collectors or finance), and they
 * change exclusively through LegalEscalationService, never generic CRUD.
 */
trait LegalOnly
{
    public function viewAny(User $user): bool
    {
        return LegalEscalationService::isLegalUser($user);
    }

    public function view(User $user, mixed $record = null): bool
    {
        return LegalEscalationService::isLegalUser($user);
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

    /** Private documents (Serasa evidence, the notice sent). */
    public function downloadDocument(User $user, mixed $record = null): bool
    {
        return LegalEscalationService::isLegalUser($user);
    }
}
