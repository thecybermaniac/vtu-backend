<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $fillable = [
        'source', 'service', 'provider', 'vendor_code', 'name', 'category', 'validity',
        'price_kobo', 'cost_kobo', 'list_price_kobo', 'active',
    ];

    // cost_kobo is our margin data, not for customers.
    protected $hidden = ['price_kobo', 'list_price_kobo', 'cost_kobo', 'source'];

    protected $appends = ['price', 'list_price'];

    protected function casts(): array
    {
        return [
            'price_kobo'      => 'integer',
            'cost_kobo'       => 'integer',
            'list_price_kobo' => 'integer',
            'active'          => 'boolean',
        ];
    }

    protected function price(): Attribute
    {
        return Attribute::get(fn () => Money::toNaira((int) $this->price_kobo));
    }

    protected function listPrice(): Attribute
    {
        return Attribute::get(fn () => $this->list_price_kobo === null ? null : Money::toNaira((int) $this->list_price_kobo));
    }
}
