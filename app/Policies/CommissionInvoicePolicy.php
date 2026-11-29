<?php

declare(strict_types=1);

namespace App\Policies;

use App\Policies\Concerns\FinanceReadOnly;

class CommissionInvoicePolicy
{
    use FinanceReadOnly;
}
