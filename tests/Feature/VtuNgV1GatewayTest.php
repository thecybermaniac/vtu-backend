<?php

use App\Models\Purchase;
use App\Models\User;
use App\Services\VtuNgV1Client;
use App\Services\VtuNgV1Gateway;
use App\Support\VendorOutcome;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config(['services.vtu' => [
        'driver' => 'v1', 'api_key' => 'vtu_sk_test_abc', 'base_url' => 'https://api.vtu.ng/v1',
        'webhook_secret' => 'whsec_test',
    ]]);
    $this->user = User::factory()->create();
    $this->gateway = app(VtuNgV1Gateway::class);
});

function p1(string $service = 'airtime', array $meta = [], array $o = []): Purchase
{
    return Purchase::create(array_merge([
        'user_id' => User::first()->id, 'service' => $service, 'provider' => 'mtn',
        'customer_ref' => '08031234567', 'amount_kobo' => 100_050, 'status' => 'debited',
        'request_id' => 'ez_v1_' . uniqid(), 'idempotency_key' => 'k-' . uniqid(), 'fingerprint' => 'x',
        'meta' => $meta, 'submitted_at' => now(),
    ], $o));
}

function tx(string $state, array $extra = [], bool $final = false): array
{
    return ['message' => 'ok', 'transaction' => array_merge([
        'reference' => 'BILL2026TEST1',
        'status' => ['value' => $state, 'is_final' => $final],
        'metadata' => [],
    ], $extra)];
}

// ── Purchase replies ──────────────────────────────────────────────────────

it('treats the documented 201 processing reply as pending and keeps the vendor reference', function () {
    Http::fake(['api.vtu.ng/v1/bills/airtime' => Http::response(tx('processing'), 201)]);

    $o = $this->gateway->purchase(p1());

    expect($o->status)->toBe(VendorOutcome::PENDING)->and($o->reference)->toBe('BILL2026TEST1');
});

it('classifies purchase replies', function (int $http, array|string|null $body, string $expected) {
    Http::fake(['api.vtu.ng/v1/bills/airtime' => Http::response($body ?? '', $http)]);

    expect($this->gateway->purchase(p1())->status)->toBe($expected);
})->with([
    'completed at once (ePIN-style)'    => [201, tx('completed', [], true), VendorOutcome::SUCCESS],
    'processing'                        => [201, tx('processing'), VendorOutcome::PENDING],
    'unknown status value'              => [201, tx('on_the_moon'), VendorOutcome::PENDING],
    'failed'                            => [201, tx('failed', [], true), VendorOutcome::FAILED],
    'refunded'                          => [201, tx('refunded', [], true), VendorOutcome::FAILED],
    'cancelled'                         => [201, tx('cancelled', [], true), VendorOutcome::FAILED],
    'validation error'                  => [422, ['error' => ['code' => 'validation_failed', 'message' => 'Invalid phone']], VendorOutcome::FAILED],
    'meter cannot vend'                 => [422, ['error' => ['code' => 'meter_cannot_vend', 'message' => 'x']], VendorOutcome::FAILED],
    'rate limited (not processed)'      => [429, ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'slow']], VendorOutcome::FAILED],
    'idempotent request in progress'    => [409, ['error' => ['code' => 'idempotency_request_in_progress', 'message' => 'wait']], VendorOutcome::PENDING],
    'service unavailable'               => [503, ['error' => ['code' => 'service_unavailable', 'message' => 'down']], VendorOutcome::PENDING],
    '500 with no body'                  => [500, null, VendorOutcome::PENDING],
    '502 html'                          => [502, '<html>bad gateway</html>', VendorOutcome::PENDING],
    '200 with an unrecognised body'     => [200, ['hello' => 'world'], VendorOutcome::PENDING],
    '408 timeout'                       => [408, null, VendorOutcome::PENDING],
    'bare 400 with no body'             => [400, null, VendorOutcome::FAILED],
]);

it('hides operational problems from customers and raises a critical alert', function (string $code, int $http) {
    Http::fake(['api.vtu.ng/v1/bills/airtime' => Http::response(['error' => ['code' => $code, 'message' => 'Wallet balance too low for this purchase']], $http)]);
    Log::spy();

    $o = $this->gateway->purchase(p1());

    expect($o->status)->toBe(VendorOutcome::FAILED)
        ->and($o->message)->toBe('This service is temporarily unavailable. Please try again later.')
        ->and($o->message)->not->toContain('Wallet');
    Log::shouldHaveReceived('critical')->once();
})->with([
    'our vendor wallet is empty' => ['insufficient_funds', 422],
    'bad key'                    => ['authentication_failed', 401],
    'missing scope'              => ['invalid_scope', 403],
    'live key on sandbox host'   => ['environment_mismatch', 403],
    'key restricted'             => ['key_restricted', 429],
    'key paused for failures'    => ['too_many_failed_requests', 429],
]);

it('extracts the electricity token and only whitelisted details', function () {
    Http::fake(['api.vtu.ng/v1/transactions/*' => Http::response(tx('completed', ['metadata' => [
        'bill_type' => 'Electricity', 'meter_number' => '123', 'electricity_token' => '1234 5678 9012 3456 7890',
        'electricity_units' => '45.0', 'internal_note' => 'secret', 'vat_amount' => '3.2',
    ]], true))]);

    $o = $this->gateway->requery(p1('electricity', [], ['vendor_reference' => 'BILL2026TEST1']));

    expect($o->status)->toBe(VendorOutcome::SUCCESS)
        ->and($o->token)->toBe('1234 5678 9012 3456 7890')
        ->and($o->data)->toHaveKeys(['bill_type', 'meter_number', 'electricity_units'])
        ->and($o->data)->not->toHaveKey('internal_note')
        ->and($o->data)->not->toHaveKey('electricity_token');
});

// ── Network problems ──────────────────────────────────────────────────────

it('treats a timeout as unknown (pending), never failure', function () {
    Http::fake(['api.vtu.ng/v1/*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);

    expect($this->gateway->purchase(p1())->status)->toBe(VendorOutcome::PENDING);
});

it('treats "could not resolve host" as a definite failure: nothing was sent', function () {
    Http::fake(['api.vtu.ng/v1/*' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host: api.vtu.ng')]);

    expect($this->gateway->purchase(p1())->status)->toBe(VendorOutcome::FAILED);
});

it('fails fast without sending anything when no API key is configured', function () {
    config(['services.vtu.api_key' => '']);
    Http::fake();
    Log::spy();

    expect($this->gateway->purchase(p1())->status)->toBe(VendorOutcome::FAILED);
    Http::assertNothingSent();
    Log::shouldHaveReceived('critical')->once();
});

// ── Payloads ──────────────────────────────────────────────────────────────

it('sends the right endpoint, fields, bearer key and a stable idempotency key per service', function (string $service, string $provider, array $meta, string $path, array $expected, array $absent) {
    Http::fake(['api.vtu.ng/v1/*' => Http::response(tx('processing'), 201)]);
    $p = p1($service, $meta, ['provider' => $provider]);

    $this->gateway->purchase($p);

    Http::assertSent(function ($r) use ($p, $path, $expected, $absent) {
        if ($r->url() !== "https://api.vtu.ng/v1{$path}" || $r->method() !== 'POST') {
            return false;
        }
        foreach ($expected as $k => $v) {
            if ($r[$k] !== $v) {
                return false;
            }
        }
        foreach ($absent as $k) {
            if (array_key_exists($k, $r->data())) {
                return false;
            }
        }

        return $r->hasHeader('Authorization', 'Bearer vtu_sk_test_abc')
            && $r->header('Idempotency-Key')[0] === app(VtuNgV1Gateway::class)->vendorKey($p);
    });
})->with([
    'airtime'             => ['airtime', 'mtn', [], '/bills/airtime', ['network' => 'mtn', 'phone' => '08031234567', 'amount' => 1000.5], []],
    '9mobile is t2mobile' => ['airtime', '9mobile', [], '/bills/airtime', ['network' => 't2mobile'], []],
    'data sends no amount' => ['data', 'glo', ['vendor_code' => 'glo-1gb-300'], '/bills/data', ['network' => 'glo', 'variation_code' => 'glo-1gb-300'], ['amount']],
    'electricity'         => ['electricity', 'ikeja-electric', ['meter_type' => 'postpaid'], '/bills/electricity', ['disco_slug' => 'ikedc', 'meter_number' => '08031234567', 'meter_type' => 'postpaid', 'amount' => 1000.5], []],
    'betting lowercases'  => ['betting', 'Bet9ja', [], '/bills/bet-funding', ['provider' => 'bet9ja', 'account_id' => '08031234567', 'amount' => 1000.5], []],
    'tv package change'   => ['tv', 'dstv', ['vendor_code' => 'dstv-compact'], '/bills/cable-tv', ['provider' => 'dstv', 'smartcard_number' => '08031234567', 'subscription_type' => 'change', 'variation_code' => 'dstv-compact'], ['amount']],
    'tv renewal'          => ['tv', 'gotv', [], '/bills/cable-tv', ['provider' => 'gotv', 'subscription_type' => 'renew', 'amount' => 1000.5], ['variation_code']],
]);

it('maps every app DisCo name to a vtu.ng slug', function (string $app, string $slug) {
    Http::fake(['api.vtu.ng/v1/*' => Http::response(tx('processing'), 201)]);
    $this->gateway->purchase(p1('electricity', ['meter_type' => 'prepaid'], ['provider' => $app]));

    Http::assertSent(fn ($r) => $r['disco_slug'] === $slug);
})->with([
    ['ikeja-electric', 'ikedc'], ['eko-electric', 'ekedc'], ['kano-electric', 'kedco'],
    ['portharcourt-electric', 'phed'], ['jos-electric', 'jed'], ['ibadan-electric', 'ibedc'],
    ['kaduna-electric', 'kaedco'], ['abuja-electric', 'aedc'], ['enugu-electric', 'eedc'],
    ['benin-electric', 'bedc'], ['aba-electric', 'abedc'], ['yola-electric', 'yedc'],
]);

it('refuses an unsupported provider without contacting the vendor', function () {
    Http::fake();

    $o = $this->gateway->purchase(p1('electricity', [], ['provider' => 'atlantis-electric']));

    expect($o->status)->toBe(VendorOutcome::FAILED);
    Http::assertNothingSent();
});

it('derives a stable, valid UUID idempotency key from the request id', function () {
    $a = p1(o: ['request_id' => 'ez_same']);
    $b = p1(o: ['request_id' => 'ez_same_but_different_row']);
    $key = $this->gateway->vendorKey($a);

    expect($key)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and($this->gateway->vendorKey($a))->toBe($key)
        ->and($this->gateway->vendorKey($b))->not->toBe($key);
});

// ── Requery ───────────────────────────────────────────────────────────────

it('requeries by vendor reference once we have it', function () {
    Http::fake(['api.vtu.ng/v1/transactions/*' => Http::response(tx('completed', [], true))]);

    $o = $this->gateway->requery(p1(o: ['vendor_reference' => 'BILL2026TEST1']));

    expect($o->status)->toBe(VendorOutcome::SUCCESS);
    Http::assertSent(fn ($r) => $r->method() === 'GET' && $r->url() === 'https://api.vtu.ng/v1/transactions/BILL2026TEST1');
});

it('looks an order up by its idempotency key when we never got a reference', function () {
    Http::fake(['api.vtu.ng/v1/transactions/*' => Http::response(tx('processing'))]);
    $p = p1();

    $this->gateway->requery($p);

    Http::assertSent(fn ($r) => str_contains($r->url(), '/transactions/' . $this->gateway->vendorKey($p)) && $r['type'] === 'bill_payment');
});

it('resubmits with the SAME key when the vendor has no record of a fresh order', function () {
    Http::fake([
        'api.vtu.ng/v1/transactions/*' => Http::response(['error' => ['code' => 'not_found', 'message' => 'No such transaction']], 404),
        'api.vtu.ng/v1/bills/airtime'  => Http::response(tx('processing'), 201),
    ]);
    $p = p1(o: ['submitted_at' => now()->subMinutes(5)]);

    $o = $this->gateway->requery($p);

    expect($o->status)->toBe(VendorOutcome::PENDING)->and($o->reference)->toBe('BILL2026TEST1');
    Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->header('Idempotency-Key')[0] === $this->gateway->vendorKey($p));
});

it('does not resubmit an old order: a person decides', function () {
    Http::fake(['api.vtu.ng/v1/transactions/*' => Http::response(['error' => ['code' => 'not_found', 'message' => 'x']], 404)]);
    $p = p1(o: ['submitted_at' => now()->subMinutes(90)]);

    expect($this->gateway->requery($p)->status)->toBe(VendorOutcome::PENDING);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
});

it('does not resubmit when a 404 comes for an order whose vendor reference we already hold', function () {
    Http::fake(['api.vtu.ng/v1/transactions/*' => Http::response(['error' => ['code' => 'not_found', 'message' => 'x']], 404)]);

    expect($this->gateway->requery(p1(o: ['vendor_reference' => 'BILL2026TEST1']))->status)->toBe(VendorOutcome::PENDING);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
});

it('classifies requery replies', function (int $http, array|string|null $body, string $expected) {
    Http::fake(['api.vtu.ng/v1/transactions/*' => Http::response($body ?? '', $http)]);

    expect($this->gateway->requery(p1(o: ['vendor_reference' => 'BILL2026TEST1']))->status)->toBe($expected);
})->with([
    'completed'               => [200, tx('completed', [], true), VendorOutcome::SUCCESS],
    'still processing'        => [200, tx('processing'), VendorOutcome::PENDING],
    'failed'                  => [200, tx('failed', [], true), VendorOutcome::FAILED],
    'refunded'                => [200, tx('refunded', [], true), VendorOutcome::FAILED],
    'polled too often'        => [429, ['error' => ['code' => 'polling_too_frequent', 'message' => 'slow down']], VendorOutcome::PENDING],
    'rate limited'            => [429, ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'x']], VendorOutcome::PENDING],
    'server error'            => [503, null, VendorOutcome::PENDING],
    'a 4xx is NOT a failure on a status check' => [422, ['error' => ['code' => 'validation_failed', 'message' => 'x']], VendorOutcome::PENDING],
]);

it('stays pending when a status check cannot reach the vendor', function () {
    Http::fake(['api.vtu.ng/v1/*' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host')]);

    expect($this->gateway->requery(p1(o: ['vendor_reference' => 'BILL2026TEST1']))->status)->toBe(VendorOutcome::PENDING);
});

// ── Verification ──────────────────────────────────────────────────────────

it('verifies a meter and reports the DisCo minimum in kobo', function () {
    Http::fake(['api.vtu.ng/v1/bills/electricity/verify-meter' => Http::response([
        'message' => 'Meter verified successfully.',
        'verification' => ['customer_name' => 'ENGR JOHN DOE', 'address' => '12 EXAMPLE ST', 'minimum_purchase_amount' => 500, 'service_band' => 'A'],
    ])]);

    $v = $this->gateway->verify('electricity', 'ikeja-electric', '45012345678', 'prepaid');

    expect($v->ok)->toBeTrue()->and($v->name)->toBe('ENGR JOHN DOE')->and($v->minAmountKobo)->toBe(50_000)
        ->and($v->details)->toHaveKey('address')->and($v->details)->not->toHaveKey('service_band');
    Http::assertSent(fn ($r) => $r['disco_slug'] === 'ikedc' && $r['meter_type'] === 'prepaid' && $r['meter_number'] === '45012345678');
});

it('reports a meter that cannot vend as not ok, with the vendor message', function () {
    Http::fake(['api.vtu.ng/v1/bills/electricity/verify-meter' => Http::response(['error' => ['code' => 'meter_cannot_vend', 'message' => 'Meter not recognised']], 422)]);

    $v = $this->gateway->verify('electricity', 'ikeja-electric', '000', 'prepaid');

    expect($v->ok)->toBeFalse()->and($v->message)->toBe('Meter not recognised');
});

it('verifies smartcards and betting accounts', function () {
    Http::fake([
        'api.vtu.ng/v1/bills/cable-tv/verify-smartcard'   => Http::response(['verification' => ['customer_name' => 'JANE DOE', 'current_bouquet' => 'Compact', 'renewal_amount' => 15700]]),
        'api.vtu.ng/v1/bills/bet-funding/verify-account'  => Http::response(['validation' => ['name' => 'JOHN BETTOR']]),
    ]);

    expect($this->gateway->verify('tv', 'dstv', '7012345678')->name)->toBe('JANE DOE')
        ->and($this->gateway->verify('betting', 'Bet9ja', '1234')->name)->toBe('JOHN BETTOR');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), 'verify-account') && $r['provider'] === 'bet9ja' && $r['account_id'] === '1234');
});

it('throws, rather than guessing, when verification is unavailable', function (int $http, mixed $body) {
    Http::fake(['api.vtu.ng/v1/*' => Http::response($body ?? '', $http)]);
    Log::spy();

    expect(fn () => $this->gateway->verify('tv', 'dstv', '7012345678'))->toThrow(RuntimeException::class);
})->with([
    'vendor 503'        => [503, null],
    'unreadable body'   => [200, null],
    'wallet empty'      => [422, ['error' => ['code' => 'insufficient_funds', 'message' => 'x']]],
    'bad key'           => [401, ['error' => ['code' => 'authentication_failed', 'message' => 'x']]],
]);

// ── Webhook signature ─────────────────────────────────────────────────────

it('validates X-VTU-Signature-256 as HMAC-SHA256 of the raw body', function () {
    $client = app(VtuNgV1Client::class);
    $body = '{"event":"transaction.completed"}';
    $sig = hash_hmac('sha256', $body, 'whsec_test');

    expect($client->isValidSignature($body, $sig))->toBeTrue()
        ->and($client->isValidSignature($body, 'sha256=' . $sig))->toBeTrue()
        ->and($client->isValidSignature($body, strtoupper($sig)))->toBeTrue()
        ->and($client->isValidSignature($body . ' ', $sig))->toBeFalse()
        ->and($client->isValidSignature($body, hash_hmac('sha256', $body, 'other')))->toBeFalse()
        ->and($client->isValidSignature($body, ''))->toBeFalse()
        ->and($client->isValidSignature($body, null))->toBeFalse();
});

it('validates nothing when no webhook secret is configured', function () {
    config(['services.vtu.webhook_secret' => '']);
    $body = '{}';

    expect(app(VtuNgV1Client::class)->isValidSignature($body, hash_hmac('sha256', $body, '')))->toBeFalse();
});
