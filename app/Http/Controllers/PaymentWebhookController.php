<?php

namespace App\Http\Controllers;

use App\Payments\PaymentProviderRegistry;
use App\Services\PaymentReconciliationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;

/**
 * Public PSP webhook endpoint. Authenticity is checked by the provider
 * adapter (signature); unsigned or malformed requests are never stored.
 */
class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, PaymentProviderRegistry $providers, PaymentReconciliationService $reconciliation): JsonResponse
    {
        abort_unless($providers->has($provider), 404);

        $headers = collect($request->headers->all())
            ->mapWithKeys(fn (array $values, string $name) => [strtolower($name) => $values[0] ?? ''])
            ->all();

        try {
            $event = $reconciliation->ingest($provider, $request->getContent(), $headers);
        } catch (AuthorizationException) {
            return response()->json(['message' => 'invalid signature'], 401);
        } catch (InvalidArgumentException|JsonException) {
            return response()->json(['message' => 'invalid payload'], 422);
        }

        // 200 even for unmatched/deferred/failed: the event is stored and handled on our side,
        // so the PSP should not keep retrying.
        return response()->json(['status' => $event->processing_status]);
    }
}
