<?php

use App\Support\WeakSecret;

it('rejects the PINs everyone tries first', function (string $pin) {
    expect(WeakSecret::isWeak($pin))->toBeTrue();
})->with([
    'repeated'      => ['000000'], 'repeated 7s' => ['777777'], 'repeated 4' => ['1111'],
    'ascending'     => ['123456'], 'ascending 4' => ['2345'], 'wraps' => ['890123'],
    'descending'    => ['654321'], 'descending 4' => ['8765'],
    'pair repeat'   => ['121212'], 'pair 4' => ['5656'],
    'triple repeat' => ['123123'], 'triple 6' => ['456456'],
    'common'        => ['112233'], 'common 2' => ['159753'], 'common 4' => ['2580'],
    'not digits'    => ['12a456'], 'empty' => [''],
]);

it('accepts PINs that are not obviously guessable', function (string $pin) {
    expect(WeakSecret::isWeak($pin))->toBeFalse();
})->with(['482915', '907316', '350862', '7391', '5028']);
