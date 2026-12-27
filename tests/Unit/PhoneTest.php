<?php

use App\Support\Phone;

it('writes every common Nigerian format the same way', function (string $input) {
    expect(Phone::normalize($input))->toBe('+2348031234567');
})->with([
    'local'              => ['08031234567'],
    'international plus' => ['+2348031234567'],
    'international'      => ['2348031234567'],
    'no leading zero'    => ['8031234567'],
    'spaces'             => ['0803 123 4567'],
    'dashes'             => ['0803-123-4567'],
    'brackets and plus'  => ['+234 (803) 123 4567'],
    'padded'             => ['  08031234567  '],
]);

it('rejects things that are not a Nigerian mobile number', function (?string $input) {
    expect(Phone::normalize($input))->toBeNull();
})->with([
    'empty'            => [''],
    'null'             => [null],
    'letters'          => ['abcdefghijk'],
    'too short'        => ['0803123456'],
    'too long'         => ['080312345678'],
    'landline-ish 01'  => ['012345678'],
    'starts with 1'    => ['+2341031234567'],
    'other country'    => ['+14155552671'],
    'ghana'            => ['+233244123456'],
    'injection'        => ["08031234567'; DROP TABLE users;--"],
]);

it('lists every way the same number may already be stored', function () {
    expect(Phone::variants('+2348031234567'))->toBe(['+2348031234567', '2348031234567', '08031234567', '8031234567']);
});

it('gives the same rate-limit key however the number is written, and a safe key for rubbish', function () {
    expect(Phone::key('08031234567'))->toBe(Phone::key('+234 803 123 4567'))
        ->and(Phone::key('not a number'))->toBe('raw:not a number')
        ->and(Phone::key('NOT a number'))->toBe(Phone::key('not a number'));
});
