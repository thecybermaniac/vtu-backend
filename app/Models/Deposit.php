<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Deposit extends Model
{
    public const PURPOSE_FUNDING   = 'wallet_funding';
    public const PURPOSE_CARD_LINK = 'card_link';

    public const STATUS_PENDING = 'pending';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED  = 'failed';

    // Only server code (DepositService) ever writes a Deposit; request data is
    // never mass-assigned into it.
    protected $fillable = [
        'user_id', 'reference', 'purpose', 'amount_kobo', 'currency', 'status',
        'channel', 'gateway_response', 'user_card_id', 'paid_at', 'credited_at',
    ];

    protected $hidden = ['amount_kobo'];

    protected $appends = ['amount'];

    protected function casts(): array
    {
        return [
            'amount_kobo' => 'integer',
            'paid_at'     => 'datetime',
            'credited_at' => 'datetime',
        ];
    }

    protected function amount(): Attribute
    {
        return Attribute::get(fn () => Money::toNaira((int) $this->amount_kobo));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
