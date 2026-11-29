<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Monthly commission invoice for one school. */
class CommissionInvoice extends Model
{
    use Auditable;

    protected $fillable = ['school_id', 'period_start', 'period_end', 'total_cents', 'status', 'closed_by'];

    protected function casts(): array
    {
        return ['period_start' => 'date', 'period_end' => 'date', 'total_cents' => 'integer'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CommissionInvoiceLine::class);
    }
}
