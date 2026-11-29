<?php

namespace App\Payments\Data;

use Carbon\CarbonImmutable;

final readonly class ChargeResult
{
    public function __construct(
        public string $providerChargeId,
        public ?string $pixCopyPaste = null,
        public ?string $boletoDigitableLine = null,
        public ?string $boletoUrl = null,
        public ?CarbonImmutable $expiresAt = null,
    ) {}
}
