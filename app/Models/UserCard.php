<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserCard extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'authorization_code',
        'bank',
        'card_type',
        'brand',
        'last4',
        'exp_month',
        'exp_year',
        'signature',
        'reusable',
        'is_default',
    ];

    protected $casts = [
        'reusable' => 'boolean',
        'is_default' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
