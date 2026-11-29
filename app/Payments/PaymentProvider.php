<?php

namespace App\Payments;

use App\Payments\Data\ChargeRequest;
use App\Payments\Data\ChargeResult;
use App\Payments\Data\ProviderEvent;

/**
 * PSP adapter. Each provider maps its API and webhook format to these DTOs so
 * reconciliation never depends on a specific PSP.
 */
interface PaymentProvider
{
    public function key(): string;

    public function createCharge(ChargeRequest $request): ChargeResult;

    /** Authenticate a webhook from the raw body and request headers (lower-cased names). */
    public function verifyWebhook(string $rawBody, array $headers): bool;

    public function parseWebhook(string $rawBody): ProviderEvent;
}
