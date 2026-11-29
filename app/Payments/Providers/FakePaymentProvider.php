<?php

namespace App\Payments\Providers;

use App\Payments\Data\ChargeRequest;
use App\Payments\Data\ChargeResult;
use App\Payments\Data\ProviderEvent;
use App\Payments\PaymentProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Sandbox adapter: issues fictional Pix/boleto data and accepts webhooks
 * signed with HMAC-SHA256 of the raw body (header X-Fake-Signature).
 * Moves no real money.
 */
class FakePaymentProvider implements PaymentProvider
{
    public function key(): string
    {
        return 'fake';
    }

    public function createCharge(ChargeRequest $request): ChargeResult
    {
        $id = 'fake_ch_'.Str::lower(Str::random(20));

        return $request->method === 'boleto'
            ? new ChargeResult(
                providerChargeId: $id,
                boletoDigitableLine: '00190.00009 0'.random_int(1000, 9999).'.000000 00000.000000 1 '.str_pad((string) $request->amountCents, 14, '0', STR_PAD_LEFT),
                boletoUrl: 'https://sandbox.invalid/boleto/'.$id,
                expiresAt: $request->dueDate->endOfDay(),
            )
            : new ChargeResult(
                providerChargeId: $id,
                pixCopyPaste: '00020126SANDBOX'.strtoupper($id).'5204000053039865802BR',
                expiresAt: $request->dueDate->endOfDay(),
            );
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        $secret = (string) config('payments.providers.fake.webhook_secret');
        $signature = (string) ($headers['x-fake-signature'] ?? '');

        return $secret !== '' && $signature !== '' && hash_equals(self::sign($rawBody, $secret), $signature);
    }

    public function parseWebhook(string $rawBody): ProviderEvent
    {
        $data = json_decode($rawBody, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($data) || blank($data['id'] ?? null) || ! in_array($data['type'] ?? null, ProviderEvent::TYPES, true)) {
            throw new InvalidArgumentException('Webhook inválido.');
        }

        return new ProviderEvent(
            idempotencyKey: (string) $data['id'],
            type: $data['type'],
            providerChargeId: $data['charge_id'] ?? null,
            providerTransactionId: $data['transaction_id'] ?? null,
            parentProviderTransactionId: $data['parent_transaction_id'] ?? null,
            amountCents: (int) ($data['amount_cents'] ?? 0),
            feeCents: (int) ($data['fee_cents'] ?? 0),
            occurredAt: isset($data['occurred_at']) ? CarbonImmutable::parse($data['occurred_at']) : null,
        );
    }

    public static function sign(string $rawBody, ?string $secret = null): string
    {
        return hash_hmac('sha256', $rawBody, $secret ?? (string) config('payments.providers.fake.webhook_secret'));
    }
}
