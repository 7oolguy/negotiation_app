<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pix/boleto issued at the PSP. "created" means issued, never paid. */
class PaymentCharge extends Model
{
    use Auditable;

    public const METHOD_PIX = 'pix';

    public const METHOD_BOLETO = 'boleto';

    public const STATUS_CREATED = 'created';

    public const STATUS_PARTIALLY_PAID = 'partially_paid';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_CREATED => 'Emitida',
        self::STATUS_PARTIALLY_PAID => 'Paga parcialmente',
        self::STATUS_PAID => 'Paga',
        self::STATUS_CANCELLED => 'Cancelada',
        self::STATUS_EXPIRED => 'Expirada',
    ];

    protected $fillable = [
        'school_payment_account_id', 'guardian_id', 'provider', 'provider_charge_id', 'method', 'amount_cents',
        'due_date', 'status', 'public_token', 'pix_copy_paste', 'boleto_digitable_line', 'boleto_url',
        'expires_at', 'created_by',
    ];

    protected $hidden = ['public_token'];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'due_date' => 'date',
            'expires_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(SchoolPaymentAccount::class, 'school_payment_account_id');
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PaymentChargeItem::class)->orderBy('position');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }
}
