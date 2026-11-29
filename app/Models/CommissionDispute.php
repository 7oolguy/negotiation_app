<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Contested commission: held out of invoices until resolved. */
class CommissionDispute extends Model
{
    use Auditable;

    public const STATUS_OPEN = 'open';

    /** Commission stands and becomes invoiceable again. */
    public const STATUS_UPHELD = 'upheld';

    /** Commission is cancelled through a reversal entry. */
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'commission_entry_id', 'status', 'reason', 'opened_by', 'resolution', 'resolved_by', 'resolved_at',
    ];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(CommissionEntry::class, 'commission_entry_id');
    }
}
