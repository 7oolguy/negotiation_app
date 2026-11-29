<?php

namespace App\Payments\Data;

use Carbon\CarbonImmutable;

/** Provider-agnostic webhook event. */
final readonly class ProviderEvent
{
    public const PAYMENT_CONFIRMED = 'payment_confirmed';

    public const PAYMENT_SETTLED = 'payment_settled';

    public const PAYMENT_REFUNDED = 'payment_refunded';

    public const CHARGE_CANCELLED = 'charge_cancelled';

    public const CHARGE_EXPIRED = 'charge_expired';

    public const TYPES = [
        self::PAYMENT_CONFIRMED, self::PAYMENT_SETTLED, self::PAYMENT_REFUNDED,
        self::CHARGE_CANCELLED, self::CHARGE_EXPIRED,
    ];

    public function __construct(
        public string $idempotencyKey,
        public string $type,
        public ?string $providerChargeId,
        public ?string $providerTransactionId = null,
        public ?string $parentProviderTransactionId = null, // refunds: the payment being refunded
        public int $amountCents = 0,
        public int $feeCents = 0,
        public ?CarbonImmutable $occurredAt = null,
    ) {}
}
