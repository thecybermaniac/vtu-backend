<?php

use App\Support\CallPacer;

/** A pacer on a fake clock: sleeping advances time and is recorded. */
function fakePacer(int $max, float &$now, array &$slept): CallPacer
{
    return new CallPacer(
        $max,
        function () use (&$now) { return $now; },
        function (float $s) use (&$now, &$slept) { $slept[] = round($s, 2); $now += $s; },
    );
}

it('lets calls through without waiting while under the limit', function () {
    $now = 1000.0; $slept = [];
    $pacer = fakePacer(9, $now, $slept);

    foreach (range(1, 9) as $_) {
        expect($pacer->beforeCall())->toBe(0.0);
    }

    expect($slept)->toBe([]);
});

it('waits just long enough before the call that would exceed the limit', function () {
    $now = 1000.0; $slept = [];
    $pacer = fakePacer(3, $now, $slept);

    $pacer->beforeCall(); $now += 1; $pacer->beforeCall(); $now += 1; $pacer->beforeCall(); // calls at 1000, 1001, 1002
    $now += 5;                                                                                // t = 1007

    $waited = $pacer->beforeCall(); // the oldest call (1000) leaves the window at 1060

    expect($waited)->toBe(53.25)->and($slept)->toBe([53.25])->and($now)->toBe(1060.25);
});

it('never waits when calls are spread out more than a minute apart', function () {
    $now = 0.0; $slept = [];
    $pacer = fakePacer(2, $now, $slept);

    foreach (range(1, 6) as $_) {
        $pacer->beforeCall();
        $now += 61;
    }

    expect($slept)->toBe([]);
});

it('keeps every sliding 60 second window within the limit over a long burst', function () {
    $now = 0.0; $slept = []; $times = [];
    $pacer = fakePacer(4, $now, $slept);

    foreach (range(1, 30) as $_) {
        $pacer->beforeCall();
        $times[] = $now;
        $now += 2; // the caller itself is quick
    }

    foreach ($times as $i => $t) {
        $inWindow = count(array_filter($times, fn ($u) => $u > $t - 60 && $u <= $t));
        expect($inWindow)->toBeLessThanOrEqual(4);
    }
});

it('pauses through the same sleeper and ignores non-positive pauses', function () {
    $now = 0.0; $slept = [];
    $pacer = fakePacer(9, $now, $slept);

    $pacer->pause(12);
    $pacer->pause(0);
    $pacer->pause(-3);

    expect($slept)->toBe([12.0])->and($now)->toBe(12.0);
});
