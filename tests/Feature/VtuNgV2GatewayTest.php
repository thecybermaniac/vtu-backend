<?php

use App\Models\Purchase;
use App\Models\User;
use App\Services\VtuNgV2Gateway;
use App\Support\VendorOutcome;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const TOKEN_URL = 'vtu.ng/wp-json/jwt-auth/v1/token';

beforeEach(function () {
    Cache::flush();
    $this->user = User::factory()->create();
    $this->gateway = app(VtuNgV2Gateway::class);
});

function purchaseRow(string $service = 'airtime', array $meta = [], array $override = []): Purchase
{
    return Purchase::create(array_merge([
        'user_id' => User::first()->id, 'service' => $service, 'provider' => 'mtn',
        'customer_ref' => '08031234567', 'amount_kobo' => 20_050, 'status' => 'debited',
        'request_id' => 'ez_test_' . uniqid(), 'idempotency_key' => 'k-' . uniqid(), 'fingerprint' => 'x',
        'meta' => $meta,
    ], $override));
}

function fakeVtu(array $routes): void
{
    Http::fake(array_merge([TOKEN_URL => Http::response(['token' => 'jwt-token'])], $routes));
}

// ── Purchase replies ──────────────────────────────────────────────────────

it('classifies purchase replies', function (int $http, ?array $body, string $expected) {
    fakeVtu(['vtu.ng/wp-json/api/v2/airtime' => Http::response($body ?? '', $http)]);

    $outcome = $this->gateway->purchase(purchaseRow());

    expect($outcome->status)->toBe($expected);
})->with([
    'explicit success'                   => [200, ['code' => 'success', 'message' => 'ok', 'data' => ['order_id' => 7]], VendorOutcome::SUCCESS],
    'explicit failure code'              => [200, ['code' => 'failure', 'message' => 'Service down'], VendorOutcome::FAILED],
    'error code'                         => [200, ['code' => 'error', 'message' => 'x'], VendorOutcome::FAILED],
    'insufficient vendor funds'          => [200, ['code' => 'insufficient_funds'], VendorOutcome::FAILED],
    'vendor rejects with 400'            => [400, ['code' => 'rest_invalid_param', 'message' => 'Bad phone'], VendorOutcome::FAILED],
    'vendor rejects with 422'            => [422, ['code' => 'validation_failed'], VendorOutcome::FAILED],
    'rate limited 429 (not processed)'   => [429, ['message' => 'Slow down'], VendorOutcome::FAILED],
    'request timeout 408 is ambiguous'   => [408, ['message' => 'timeout'], VendorOutcome::PENDING],
    'duplicate id 409 is ambiguous'      => [409, ['message' => 'duplicate'], VendorOutcome::PENDING],
    '500 with an error body'             => [500, ['message' => 'Internal error'], VendorOutcome::PENDING],
    '502 with no body'                   => [502, null, VendorOutcome::PENDING],
    '200 with an empty body'             => [200, null, VendorOutcome::PENDING],
    '200 with a code we do not know'     => [200, ['code' => 'brand_new_code'], VendorOutcome::PENDING],
    'success but still processing'       => [200, ['code' => 'success', 'data' => ['status' => 'processing']], VendorOutcome::PENDING],
    'success but status says failed'     => [200, ['code' => 'success', 'data' => ['status' => 'failed']], VendorOutcome::FAILED],
]);

it('extracts the order id, a token and only whitelisted details on success', function () {
    fakeVtu(['vtu.ng/wp-json/api/v2/electricity' => Http::response([
        'code' => 'success', 'message' => 'Token generated',
        'data' => ['order_id' => 991, 'token' => '1234-5678-9012', 'units' => '45.0', 'internal_secret' => 'do-not-leak', 'phone' => '0803'],
    ])]);

    $outcome = $this->gateway->purchase(purchaseRow('electricity', ['meter_type' => 'prepaid']));

    expect($outcome->status)->toBe(VendorOutcome::SUCCESS)
        ->and($outcome->reference)->toBe('991')
        ->and($outcome->token)->toBe('1234-5678-9012')
        ->and($outcome->data)->toHaveKeys(['order_id', 'units', 'phone'])
        ->and($outcome->data)->not->toHaveKey('internal_secret')
        ->and($outcome->data)->not->toHaveKey('token');
});

// ── Network problems ──────────────────────────────────────────────────────

it('treats a timeout as unknown (pending), never as a failure', function () {
    fakeVtu(['vtu.ng/wp-json/api/v2/airtime' => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds')]);

    expect($this->gateway->purchase(purchaseRow())->status)->toBe(VendorOutcome::PENDING);
});

it('treats a connection reset mid-request as unknown (pending)', function () {
    fakeVtu(['vtu.ng/wp-json/api/v2/airtime' => fn () => throw new ConnectionException('cURL error 56: Recv failure: Connection reset by peer')]);

    expect($this->gateway->purchase(purchaseRow())->status)->toBe(VendorOutcome::PENDING);
});

it('treats "could not resolve host" as a definite failure: nothing was sent', function (string $message) {
    fakeVtu(['vtu.ng/wp-json/api/v2/airtime' => fn () => throw new ConnectionException($message)]);

    expect($this->gateway->purchase(purchaseRow())->status)->toBe(VendorOutcome::FAILED);
})->with([
    'dns'     => ['cURL error 6: Could not resolve host: vtu.ng'],
    'refused' => ['cURL error 7: Failed to connect to vtu.ng port 443: Connection refused'],
]);

it('fails a purchase (safe to refund) when no token can be obtained, because nothing was sent', function () {
    Http::fake([TOKEN_URL => Http::response(['message' => 'bad credentials'], 403)]);

    expect($this->gateway->purchase(purchaseRow())->status)->toBe(VendorOutcome::FAILED);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/v2/airtime'));
});

it('retries once with a fresh token when the vendor rejects the old one', function () {
    Http::fake([
        TOKEN_URL => Http::sequence()->push(['token' => 'old'])->push(['token' => 'fresh']),
        'vtu.ng/wp-json/api/v2/airtime' => Http::sequence()
            ->push(['code' => 'jwt_auth_invalid_token', 'message' => 'Expired token'], 403)
            ->push(['code' => 'success', 'data' => ['order_id' => 5]]),
    ]);

    expect($this->gateway->purchase(purchaseRow())->status)->toBe(VendorOutcome::SUCCESS);
    Http::assertSentCount(4); // token, purchase(rejected), token, purchase
});

// ── Requery replies ───────────────────────────────────────────────────────

it('classifies requery replies conservatively', function (int $http, ?array $body, string $expected) {
    fakeVtu(['vtu.ng/wp-json/api/v2/requery' => Http::response($body ?? '', $http)]);

    $outcome = $this->gateway->requery(purchaseRow());

    expect($outcome->status)->toBe($expected);
})->with([
    'explicit completed'                 => [200, ['code' => 'success', 'data' => ['status' => 'completed']], VendorOutcome::SUCCESS],
    'delivered'                          => [200, ['code' => 'success', 'data' => ['order_status' => 'delivered']], VendorOutcome::SUCCESS],
    'lookup ok but no order status'      => [200, ['code' => 'success'], VendorOutcome::PENDING],
    'lookup ok, still processing'        => [200, ['code' => 'success', 'data' => ['status' => 'processing']], VendorOutcome::PENDING],
    'order failed'                       => [200, ['code' => 'success', 'data' => ['status' => 'failed']], VendorOutcome::FAILED],
    'order refunded'                     => [200, ['code' => 'success', 'data' => ['status' => 'refunded']], VendorOutcome::FAILED],
    'order cancelled'                    => [200, ['code' => 'success', 'data' => ['status' => 'cancelled']], VendorOutcome::FAILED],
    'not found is NOT proof of failure'  => [404, ['code' => 'not_found', 'message' => 'No such order'], VendorOutcome::PENDING],
    'client error is NOT a failure here' => [400, ['message' => 'bad request'], VendorOutcome::PENDING],
    'server error'                       => [503, null, VendorOutcome::PENDING],
    'unrecognised reply'                 => [200, ['weird' => true], VendorOutcome::PENDING],
]);

it('stays pending when the requery itself cannot reach the vendor', function () {
    fakeVtu(['vtu.ng/wp-json/api/v2/requery' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host')]);

    expect($this->gateway->requery(purchaseRow())->status)->toBe(VendorOutcome::PENDING);
});

it('requeries by the same request id the purchase was sent with', function () {
    fakeVtu(['vtu.ng/wp-json/api/v2/requery' => Http::response(['code' => 'success', 'data' => ['status' => 'completed']])]);
    $p = purchaseRow();

    $this->gateway->requery($p);

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/v2/requery') && $r['request_id'] === $p->request_id);
});

// ── Payloads ──────────────────────────────────────────────────────────────

it('sends our deterministic request id and the right fields for each service', function (string $service, array $meta, string $path, array $expected) {
    fakeVtu(["vtu.ng/wp-json/api/v2/{$path}" => Http::response(['code' => 'success', 'data' => []])]);
    $p = purchaseRow($service, $meta, ['provider' => $service === 'electricity' ? 'ikeja-electric' : 'mtn']);

    $this->gateway->purchase($p);

    Http::assertSent(function ($r) use ($p, $path, $expected) {
        if (! str_ends_with($r->url(), "/api/v2/{$path}")) {
            return false;
        }

        foreach ($expected as $key => $value) {
            if ($r[$key] !== $value) {
                return false;
            }
        }

        return $r['request_id'] === $p->request_id;
    });
})->with([
    'airtime'     => ['airtime', [], 'airtime', ['phone' => '08031234567', 'service_id' => 'mtn', 'amount' => 200.5]],
    'data'        => ['data', ['vendor_code' => '2682'], 'data', ['phone' => '08031234567', 'service_id' => 'mtn', 'variation_id' => 2682]],
    'electricity' => ['electricity', ['meter_type' => 'prepaid'], 'electricity', ['customer_id' => '08031234567', 'service_id' => 'ikeja-electric', 'variation_id' => 'prepaid', 'amount' => 200.5]],
    'tv package'  => ['tv', ['vendor_code' => '77', 'subscription_type' => 'change'], 'tv', ['variation_id' => '77', 'subscription_type' => 'change', 'amount' => 200.5]],
]);

it('never reuses a request id between two purchases', function () {
    expect(purchaseRow()->request_id)->not->toBe(purchaseRow()->request_id);
});
