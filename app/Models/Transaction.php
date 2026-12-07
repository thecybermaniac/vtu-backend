<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Transaction extends Model
{
    public const TYPE_CREDIT = 'credit';
    public const TYPE_DEBIT  = 'debit';

    public const STATUS_PENDING  = 'pending';
    public const STATUS_SUCCESS  = 'success';
    public const STATUS_FAILED   = 'failed';
    public const STATUS_REVERSED = 'reversed';

    // Amounts are integer kobo in the database. The API keeps exposing naira
    // decimal strings (amount, balance_before, balance_after) via the
    // accessors below, so existing clients are unaffected.
    protected $fillable = [
        'user_id',
        'type',
        'category',
        'amount_kobo',
        'balance_before_kobo',
        'balance_after_kobo',
        'description',
        'reference',
        'idempotency_key',
        'reverses_transaction_id',
        'status',
        'transactable_type',
        'transactable_id',
    ];

    protected $hidden = [
        'amount_kobo',
        'balance_before_kobo',
        'balance_after_kobo',
        'idempotency_key',
    ];

    protected $appends = [
        'amount',
        'balance_before',
        'balance_after',
    ];

    protected function casts(): array
    {
        return [
            'amount_kobo'         => 'integer',
            'balance_before_kobo' => 'integer',
            'balance_after_kobo'  => 'integer',
        ];
    }

    protected function amount(): Attribute
    {
        return Attribute::get(fn () => Money::toNaira((int) $this->amount_kobo));
    }

    protected function balanceBefore(): Attribute
    {
        return Attribute::get(fn () => Money::toNaira((int) $this->balance_before_kobo));
    }

    protected function balanceAfter(): Attribute
    {
        return Attribute::get(fn () => Money::toNaira((int) $this->balance_after_kobo));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reversedTransaction(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_transaction_id');
    }

    // Polymorphic — links back to the source (UserTask, Bill, etc.)
    public function transactable(): MorphTo
    {
        return $this->morphTo();
    }
}
