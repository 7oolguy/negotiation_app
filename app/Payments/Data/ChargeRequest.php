<?php

namespace App\Payments\Data;

use Carbon\CarbonImmutable;

final readonly class ChargeRequest
{
    public function __construct(
        public string $method, // pix | boleto
        public int $amountCents,
        public CarbonImmutable $dueDate,
        public ?string $beneficiaryAccountRef,
        public string $payerName,
        public string $payerDocument,
        public string $reference, // our idempotency reference for the PSP
    ) {}
}
