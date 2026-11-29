<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Extrajudicial notice (notificação extrajudicial). Internal legal record; changes only via LegalEscalationService. */
class ExtrajudicialNotice extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_RESPONDED = 'responded';

    public const STATUS_CANCELLED = 'cancelled';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_DRAFT => 'Rascunho',
        self::STATUS_SENT => 'Enviada',
        self::STATUS_DELIVERED => 'Entregue',
        self::STATUS_RETURNED => 'Devolvida',
        self::STATUS_RESPONDED => 'Respondida',
        self::STATUS_CANCELLED => 'Cancelada',
    ];

    /** Sent or delivered and not yet answered: the response deadline is running. */
    public const AWAITING_RESPONSE = [self::STATUS_SENT, self::STATUS_DELIVERED];

    protected $fillable = [
        'debt_id', 'status', 'document_checklist', 'notice_path', 'notice_original_name', 'delivery_method',
        'tracking_code', 'sent_on', 'delivered_on', 'response_deadline', 'responded_on', 'response_notes', 'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'document_checklist' => 'array',
            'sent_on' => 'date',
            'delivered_on' => 'date',
            'response_deadline' => 'date',
            'responded_on' => 'date',
        ];
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Checklist items (from config) not yet checked. @return list<string> labels */
    public function missingDocuments(): array
    {
        $checked = $this->document_checklist ?? [];

        return collect(config('legal.notice_checklist'))
            ->reject(fn (string $label, string $key): bool => (bool) ($checked[$key] ?? false))
            ->values()
            ->all();
    }

    public function scopeAwaitingResponse(Builder $query): Builder
    {
        return $query->whereIn('status', self::AWAITING_RESPONSE);
    }
}
