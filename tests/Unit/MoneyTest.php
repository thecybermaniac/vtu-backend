<?php

use App\Support\Money;

it('converts naira to kobo exactly', function (string|int|float $naira, int $kobo) {
    expect(Money::toKobo($naira))->toBe($kobo);
})->with([
    'whole int'         => [1500, 150000],
    'whole string'      => ['1500', 150000],
    'one decimal'       => ['1500.5', 150050],
    'two decimals'      => ['1500.50', 150050],
    'float noise safe'  => [0.29, 29],
    'float 19.99'       => [19.99, 1999],
    'zero'              => ['0', 0],
]);

it('rejects invalid naira amounts', function (string|int|float $naira) {
    Money::toKobo($naira);
})->with([
    'negative'          => ['-5'],
    'three decimals'    => ['10.001'],
    'text'              => ['abc'],
    'empty'             => [''],
    'scientific'        => ['1e3'],
])->throws(InvalidArgumentException::class);

it('formats kobo as naira strings', function () {
    expect(Money::toNaira(150050))->toBe('1500.50')
        ->and(Money::toNaira(5))->toBe('0.05')
        ->and(Money::toNaira(0))->toBe('0.00')
        ->and(Money::format(150050))->toBe('₦1,500.50');
});
