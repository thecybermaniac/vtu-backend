<?php

use App\Support\CallPacer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    // The real pacer would sleep; tests use one that never does.
    app()->instance(CallPacer::class, new CallPacer(10_000, fn () => microtime(true), fn () => null));

    config(['services.vtu' => ['driver' => 'v1', 'api_key' => 'vtu_sk_test_x', 'base_url' => 'https://sandbox.vtu.ng/v1', 'webhook_secret' => 'x']]);
});

function sbxTx(string $state, string $ref): array
{
    return ['message' => 'ok', 'transaction' => ['reference' => $ref, 'status' => ['value' => $state, 'is_final' => $state !== 'processing'], 'metadata' => []]];
}

/** A sandbox that behaves as documented: the last 4 digits of the phone pick the final outcome. */
function documentedSandbox(): void
{
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => [['type' => 'airtime'], ['type' => 'data']]]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => [['variation_code' => 'sbx_mtn-1gb', 'name' => 'MTN 1GB', 'amount' => 350]]]),
        'sandbox.vtu.ng/v1/bills/airtime' => function ($request) {
            $ref = 'SBX' . substr($request['phone'], -4);

            return Http::response(sbxTx('processing', $ref), 201);
        },
        'sandbox.vtu.ng/v1/transactions/*' => function ($request) {
            $ref = basename(parse_url($request->url(), PHP_URL_PATH));
            $state = str_ends_with($ref, '0000') ? 'refunded' : (str_ends_with($ref, '9999') ? 'processing' : 'completed');

            return Http::response(sbxTx($state, $ref));
        },
    ]);
}

it('refuses to run against the live API', function () {
    config(['services.vtu.base_url' => 'https://api.vtu.ng/v1']);
    Http::fake();

    $this->artisan('vtu:sandbox-check')->expectsOutputToContain('Refusing to run')->assertFailed();

    Http::assertNothingSent();
});

it('passes against a sandbox that behaves as documented', function () {
    documentedSandbox();

    $this->artisan('vtu:sandbox-check', ['--wait' => 0, '--timeout' => 0])
        ->expectsOutputToContain('All checks passed')
        ->assertSuccessful();
});

it('stays within the sandbox rate limit of 10 requests a minute', function () {
    documentedSandbox();

    $this->artisan('vtu:sandbox-check', ['--wait' => 0, '--timeout' => 0]);

    Http::assertSentCount(9);
});

it('fails loudly when the sandbox does not behave as the adapter expects', function () {
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => []]),
        // Wrong: this "sandbox" completes the 0000 case instead of refunding it.
        'sandbox.vtu.ng/v1/bills/airtime' => fn ($r) => Http::response(sbxTx('processing', 'SBX' . substr($r['phone'], -4)), 201),
        'sandbox.vtu.ng/v1/transactions/*' => Http::response(sbxTx('completed', 'X')),
    ]);

    $this->artisan('vtu:sandbox-check', ['--wait' => 0, '--timeout' => 0])
        ->expectsOutputToContain('Do not go live')
        ->assertFailed();
});

it('uses a real MTN number prefix for every test purchase, since the API validates prefixes per network', function () {
    documentedSandbox();

    $this->artisan('vtu:sandbox-check', ['--wait' => 0, '--timeout' => 0]);

    $phones = [];
    Http::assertSent(function ($r) use (&$phones) {
        if (str_ends_with($r->url(), '/bills/airtime')) {
            $phones[] = $r['phone'];
        }

        return true;
    });

    $unique = array_values(array_unique($phones)); // the replay step re-posts the first number

    expect($unique)->toHaveCount(3)
        ->and(collect($unique)->every(fn ($p) => str_starts_with($p, '0803')))->toBeTrue()
        ->and(collect($unique)->map(fn ($p) => substr($p, -4))->sort()->values()->all())->toBe(['0000', '4567', '9999']);
});

it('shows the vendor\'s real error and a hint when purchases are rejected, instead of a bare "failed"', function () {
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => [['variation_code' => 'sbx_x', 'name' => 'x', 'amount' => 1]]]),
        'sandbox.vtu.ng/v1/bills/airtime' => Http::response(['error' => ['code' => 'validation_failed', 'message' => 'The phone number does not match the selected network.']], 422),
    ]);

    $this->artisan('vtu:sandbox-check', ['--wait' => 0, '--timeout' => 0])
        ->expectsOutputToContain('HTTP 422 · validation_failed · "The phone number does not match the selected network."')
        ->expectsOutputToContain('phone prefix')
        ->expectsOutputToContain('nothing to look up')
        ->expectsOutputToContain('Do not go live')
        ->assertFailed();

    // Catalog + plans + the 3 rejected purchases. No pointless requeries or resubmits.
    Http::assertSentCount(5);
});

it('explains a missing scope', function () {
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/airtime' => Http::response(['error' => ['code' => 'invalid_scope', 'message' => 'Key lacks bills:write']], 403),
    ]);

    $this->artisan('vtu:sandbox-check', ['--wait' => 0, '--timeout' => 0])
        ->expectsOutputToContain('bills:read, bills:write and transactions:read')
        ->assertFailed();
});

it('reports a network problem instead of a status', function () {
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/airtime' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out'),
    ]);

    $this->artisan('vtu:sandbox-check', ['--wait' => 0, '--timeout' => 0])
        ->expectsOutputToContain('no answer: cURL error 28')
        ->assertFailed();
});


it('keeps checking until the sandbox finishes and shows the timeline', function () {
    $polls = [];
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/airtime' => fn ($r) => Http::response(sbxTx('processing', 'SBX' . substr($r['phone'], -4)), 201),
        // The sandbox takes three looks before it finishes the two orders it will finish.
        'sandbox.vtu.ng/v1/transactions/*' => function ($request) use (&$polls) {
            $ref = basename(parse_url($request->url(), PHP_URL_PATH));
            $polls[$ref] = ($polls[$ref] ?? 0) + 1;
            $slow = ! str_ends_with($ref, '9999') && $polls[$ref] < 3;
            $state = $slow ? 'processing' : (str_ends_with($ref, '0000') ? 'refunded' : (str_ends_with($ref, '9999') ? 'processing' : 'completed'));

            return Http::response(sbxTx($state, $ref));
        },
    ]);

    $exit = Artisan::call('vtu:sandbox-check', ['--wait' => 0, '--interval' => 0, '--timeout' => 60]);
    $out = Artisan::output();

    expect($exit)->toBe(0)
        ->and($out)->toContain('timeline: +0s processing → +0s processing → +0s completed')
        ->and($out)->toContain('timeline: +0s processing → +0s processing → +0s refunded')
        ->and($out)->toContain('All checks passed');

    expect($polls['SBX4567'])->toBe(3)->and($polls['SBX0000'])->toBe(3)->and($polls['SBX9999'])->toBe(1);
});

it('says so when the sandbox never finishes an order within the timeout', function () {
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/airtime' => fn ($r) => Http::response(sbxTx('processing', 'SBX' . substr($r['phone'], -4)), 201),
        'sandbox.vtu.ng/v1/transactions/*' => fn ($r) => Http::response(sbxTx('processing', basename(parse_url($r->url(), PHP_URL_PATH)))),
    ]);

    $exit = Artisan::call('vtu:sandbox-check', ['--wait' => 0, '--interval' => 0, '--timeout' => 0]);
    $out = Artisan::output();

    expect($exit)->toBe(1)
        ->and($out)->toContain('✗ expected success')
        ->and($out)->toContain('Still not final after 0s')
        ->and($out)->toContain('--timeout=300')
        ->and($out)->toContain('Do not go live');
});

it('shows an unexpected status word from the vendor so the adapter can be corrected', function () {
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/airtime' => fn ($r) => Http::response(sbxTx('processing', 'SBX' . substr($r['phone'], -4)), 201),
        'sandbox.vtu.ng/v1/transactions/*' => fn ($r) => Http::response(sbxTx('success_pending_ledger', basename(parse_url($r->url(), PHP_URL_PATH)))),
    ]);

    $this->artisan('vtu:sandbox-check', ['--wait' => 0, '--interval' => 0, '--timeout' => 0])
        ->expectsOutputToContain('success_pending_ledger')
        ->assertFailed();
});

it('shows rate-limit pushback on a status check rather than hiding it', function () {
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/airtime' => fn ($r) => Http::response(sbxTx('processing', 'SBX' . substr($r['phone'], -4)), 201),
        'sandbox.vtu.ng/v1/transactions/*' => Http::response(['error' => ['code' => 'polling_too_frequent', 'message' => 'Slow down']], 429),
    ]);

    $this->artisan('vtu:sandbox-check', ['--wait' => 0, '--interval' => 0, '--timeout' => 0])
        ->expectsOutputToContain('polling_too_frequent')
        ->assertFailed();
});

it('narrates its progress while it waits, so it never looks frozen', function () {
    $polls = [];
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/airtime' => fn ($r) => Http::response(sbxTx('processing', 'SBX' . substr($r['phone'], -4)), 201),
        'sandbox.vtu.ng/v1/transactions/*' => function ($request) use (&$polls) {
            $ref = basename(parse_url($request->url(), PHP_URL_PATH));
            $polls[$ref] = ($polls[$ref] ?? 0) + 1;
            $state = $polls[$ref] < 3 ? 'processing' : (str_ends_with($ref, '0000') ? 'refunded' : (str_ends_with($ref, '9999') ? 'processing' : 'completed'));

            return Http::response(sbxTx($state, $ref));
        },
    ]);

    Artisan::call('vtu:sandbox-check', ['--wait' => 0, '--interval' => 0, '--timeout' => 60]);
    $out = Artisan::output();

    expect($out)->toContain('It is not frozen')
        ->and($out)->toContain('Now following the orders until they finish')
        ->and($out)->toContain('completed: processing   refunded: processing')   // checks 1 and 2
        ->and($out)->toContain('completed: completed   refunded: refunded   → all finished') // check 3
        ->and($out)->toContain('Results:');

    // Progress comes BEFORE the results, not after.
    expect(strpos($out, 'all finished'))->toBeLessThan(strpos($out, 'Results:'));
});

it('tells the user when it is pausing for the rate limit', function () {
    // A pacer that thinks only 2 calls a minute are allowed, and does not really sleep.
    app()->instance(CallPacer::class, new CallPacer(2, fn () => 1000.0, fn () => null));
    documentedSandbox();

    Artisan::call('vtu:sandbox-check', ['--wait' => 0, '--timeout' => 0]);

    expect(Artisan::output())->toContain('pausing 60s to stay under the sandbox limit of 10 requests a minute');
});

it('does not mention pausing when calls stay under the limit', function () {
    documentedSandbox();

    Artisan::call('vtu:sandbox-check', ['--wait' => 0, '--timeout' => 0]);

    expect(Artisan::output())->not->toContain('pausing');
});

/** The sandbox as it really behaves: purchases accepted, but transactions are never stored. */
function realSandbox(): void
{
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => [['type' => 'airtime'], ['type' => 'data']]]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => [['variation_code' => 'sbx_mtn_100mb', 'name' => 'MTN 100MB (1 Day)', 'amount' => 100, 'fixed_price' => true]]]),
        'sandbox.vtu.ng/v1/bills/airtime' => fn ($r) => Http::response(sbxTx('processing', 'SBX' . substr($r['phone'], -4)), 201),
        'sandbox.vtu.ng/v1/transactions/*' => Http::response(['error' => ['code' => 'not_found', 'message' => 'Sandbox transactions are not persisted. Inspect the transaction object returned from your purchase response.']], 404),
    ]);
}

it('recognises that the sandbox does not persist transactions, and does not call that a failure', function () {
    realSandbox();

    $exit = Artisan::call('vtu:sandbox-check', ['--wait' => 0, '--interval' => 0, '--timeout' => 120]);
    $out = Artisan::output();

    expect($exit)->toBe(0)
        ->and($out)->toContain('does not store transactions')
        ->and($out)->toContain('only ever delivered by WEBHOOK')
        ->and($out)->toContain('vtu:sandbox-e2e')
        ->and($out)->toContain('n/a in the sandbox')
        ->and($out)->toContain('All checks passed')
        ->and($out)->not->toContain('✗');
});

it('stops at the first "not persisted" answer instead of polling for minutes', function () {
    realSandbox();

    Artisan::call('vtu:sandbox-check', ['--wait' => 0, '--interval' => 0, '--timeout' => 120]);

    // catalog + plans + 3 purchases + ONE lookup + the idempotent replay
    Http::assertSentCount(7);
});

it('still fails when a purchase is not accepted, even though lookups cannot be tested', function () {
    Http::fake([
        'sandbox.vtu.ng/v1/bills/catalog' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/data-plans*' => Http::response(['data' => []]),
        'sandbox.vtu.ng/v1/bills/airtime' => Http::response(['error' => ['code' => 'validation_failed', 'message' => 'bad']], 422),
    ]);

    expect(Artisan::call('vtu:sandbox-check', ['--wait' => 0, '--timeout' => 0]))->toBe(1);
});
