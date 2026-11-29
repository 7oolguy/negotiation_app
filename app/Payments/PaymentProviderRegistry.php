<?php

namespace App\Payments;

use InvalidArgumentException;

/** Resolves adapters by key from config/payments.php. */
class PaymentProviderRegistry
{
    public function get(string $key): PaymentProvider
    {
        $class = config("payments.providers.{$key}.class");

        if (! is_string($class) || ! is_subclass_of($class, PaymentProvider::class)) {
            throw new InvalidArgumentException("Provedor de pagamento desconhecido: {$key}.");
        }

        return app($class);
    }

    public function has(string $key): bool
    {
        return is_string(config("payments.providers.{$key}.class"));
    }
}
