<?php

namespace App\Console\Commands;

use App\Models\ProviderWebhookEvent;
use App\Services\PaymentReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Reprocess stored provider events that did not finish: failed (exception,
 * e.g. DB unavailable), deferred (refund that arrived before its payment) and
 * stale pending (process died between storing and processing).
 *
 * Safe to run any time: PaymentReconciliationService::process() is
 * idempotent and skips processed/unmatched events. Exponential backoff per
 * event (2^attempts minutes, capped) avoids hammering a persistent error;
 * after --max-attempts the event is left for a human and logged as critical.
 */
class RetryWebhooksCommand extends Command
{
    protected $signature = 'bomtrato:retry-webhooks
        {--max-attempts=10 : Stop retrying an event after this many attempts}
        {--stale-pending=10 : Minutes after which a pending event counts as abandoned}';

    protected $description = 'Reprocessa eventos de webhook com falha, adiados ou abandonados';

    /** Backoff ceiling, in minutes. */
    private const MAX_BACKOFF_MINUTES = 60;

    public function handle(PaymentReconciliationService $reconciliation): int
    {
        $maxAttempts = max(1, (int) $this->option('max-attempts'));
        $stalePending = now()->subMinutes(max(1, (int) $this->option('stale-pending')));

        $events = ProviderWebhookEvent::query()
            ->where('attempts', '<', $maxAttempts)
            ->where(fn ($q) => $q
                ->whereIn('processing_status', [ProviderWebhookEvent::STATUS_FAILED, ProviderWebhookEvent::STATUS_DEFERRED])
                // Fresh pending events may still be in flight in the webhook request.
                ->orWhere(fn ($q) => $q->where('processing_status', ProviderWebhookEvent::STATUS_PENDING)->where('updated_at', '<=', $stalePending)))
            ->orderBy('id') // oldest first: a payment before its refund
            ->get()
            ->filter(fn (ProviderWebhookEvent $e): bool => $this->isDue($e));

        $outcomes = [];

        foreach ($events as $event) {
            $reconciliation->process($event);
            $event->refresh();
            $outcomes[$event->processing_status] = ($outcomes[$event->processing_status] ?? 0) + 1;

            if ($event->processing_status === ProviderWebhookEvent::STATUS_FAILED && $event->attempts >= $maxAttempts) {
                // Money may be missing from the books: someone has to look at it.
                Log::critical('Webhook desistido após o limite de tentativas; requer análise manual.', [
                    'event_id' => $event->id,
                    'provider' => $event->provider,
                    'idempotency_key' => $event->idempotency_key,
                    'event_type' => $event->event_type,
                    'attempts' => $event->attempts,
                    'error' => $event->processing_error,
                ]);
            }
        }

        $this->info(sprintf('Reprocessados: %d%s', $events->count(),
            $outcomes ? ' ('.collect($outcomes)->map(fn ($n, $s) => "{$s}: {$n}")->implode(', ').')' : ''));

        return self::SUCCESS;
    }

    /** Pending events have no backoff (they were never processed); the rest wait 2^attempts minutes. */
    private function isDue(ProviderWebhookEvent $event): bool
    {
        if ($event->processing_status === ProviderWebhookEvent::STATUS_PENDING) {
            return true;
        }

        $wait = min(self::MAX_BACKOFF_MINUTES, 2 ** min($event->attempts, 10));

        return $event->updated_at->lte(now()->subMinutes($wait));
    }
}
