<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Verified PSP notification; (provider, idempotency_key) is unique. */
class ProviderWebhookEvent extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSED = 'processed';

    /** Depends on an event not received yet (out of order); retried later. */
    public const STATUS_DEFERRED = 'deferred';

    /** Refers to a charge BomTrato does not know; needs finance review. */
    public const STATUS_UNMATCHED = 'unmatched';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'provider', 'idempotency_key', 'event_type', 'provider_charge_id', 'provider_transaction_id',
        'payload', 'occurred_at', 'processing_status', 'processing_error', 'attempts', 'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'occurred_at' => 'datetime',
            'processed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
