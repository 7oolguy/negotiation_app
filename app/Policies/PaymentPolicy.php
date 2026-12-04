<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;

/**
 * The payments queue is finance-only. Payments are recorded from the case
 * page or the portal through PaymentService, never by generic CRUD.
 */
class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return PaymentService::isFinance($user);
    }

    public function view(User $user, Payment $payment): bool
    {
        return PaymentService::isFinance($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Payment $payment): bool
    {
        return false;
    }

    public function delete(User $user, Payment $payment): bool
    {
        return false;
    }

    public function downloadEvidence(User $user, Payment $payment): bool
    {
        return PaymentService::isFinance($user) || (int) $payment->reported_by === (int) $user->getKey();
    }
}
