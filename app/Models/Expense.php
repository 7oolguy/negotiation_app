<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A cost the office paid for a school, reimbursed on that month's statement. */
class Expense extends Model
{
    use Auditable, SoftDeletes;

    protected $fillable = [
        'school_id', 'debt_id', 'description', 'amount_cents', 'incurred_on', 'authorization',
        'evidence_path', 'evidence_original_name', 'statement_id', 'created_by',
    ];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'incurred_on' => 'date'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
