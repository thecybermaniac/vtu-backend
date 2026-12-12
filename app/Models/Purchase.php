<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Purchase extends Model
{
    public const STATUS_CREATED      = 'created';      // row exists, nothing charged
    public const STATUS_DEBITED      = 'debited';      // wallet charged, vendor not yet answered
    public const STATUS_PENDING      = 'pending';      // vendor outcome unknown, being requeried
    public const STATUS_SUCCESS      = 'success';
    public const STATUS_FAILED       = 'failed';       // wallet refunded if it was charged
    public const STATUS_NEEDS_REVIEW = 'needs_review'; // unresolved too long: a human decides

    public const SERVICES = ['airtime', 'data', 'betting', 'electricity', 'tv'];

    // Only server code writes a Purchase.
    protected $fillable = [
        'user_id', 'service', 'provider', 'customer_ref', 'product_id', 'amount_kobo',
        'status', 'request_id', 'idempotency_key', 'fingerprint',
        'debit_transaction_id', 'refund_transaction_id',
        'vendor_reference', 'vendor_message', 'vendor_data', 'token', 'meta', 'failure_reason',
        'attempts', 'submitted_at', 'last_checked_at', 'settled_at',
    ];

    protected $hidden = [
        'amount_kobo', 'idempotency_key', 'fingerprint', 'token', 'vendor_data', 'meta',
    ];

    protected $appends = ['amount'];

    protected function casts(): array
    {
        return [
            'amount_kobo'     => 'integer',
            'vendor_data'     => 'array',
            'meta'            => 'array',
            'token'           => 'encrypted', // an electricity token is as good as cash
            'submitted_at'    => 'datetime',
            'last_checked_at' => 'datetime',
            'settled_at'      => 'datetime',
        ];
    }

    protected function amount(): Attribute
    {
        return Attribute::get(fn () => Money::toNaira((int) $this->amount_kobo));
    }

    public function isFinal(): bool
    {
        return in_array($this->status, [self::STATUS_SUCCESS, self::STATUS_FAILED], true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
