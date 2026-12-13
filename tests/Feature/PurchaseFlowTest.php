<?php

use App\Models\Product;
use App\Models\Purchase;
use App\Models\Transaction;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\WalletService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    config(['services.vtu.driver' => 'v2']); // these tests fake the v2 API; v1 has its own file
    Cache::flush();
    $this->mock(NotificationService::class)->shouldReceive('send')->andReturnNull();

    $this->user = User::factory()->create();
    WalletService::credit($this->user, 100_000, 'Seed', notify: false); // ₦1,000
    Sanctum::actingAs($this->user);
    $this->key = 'idem-key-0001';
});

function vtu(array $routes = []): void
{
    Http::fake(array_merge([
        'vtu.ng/wp-json/jwt-auth/v1/token'      => Http::response(['token' => 'jwt']),
        'vtu.ng/wp-json/api/v2/verify-customer' => Http::response(['code' => 'success', 'data' => ['customer_name' => 'JOHN DOE']]),
        'vtu.ng/wp-json/api/v2/airtime'         => Http::response(['code' => 'success', 'message' => 'Airtime sent', 'data' => ['order_id' => 11, 'phone' => '08031234567', 'network' => 'MTN']]),
        'vtu.ng/wp-json/api/v2/data'            => Http::response(['code' => 'success', 'message' => 'Data sent', 'data' => ['order_id' => 12]]),
        'vtu.ng/wp-json/api/v2/betting'         => Http::response(['code' => 'success', 'data' => ['order_id' => 13]]),
        'vtu.ng/wp-json/api/v2/electricity'     => Http::response(['code' => 'success', 'data' => ['order_id' => 14, 'token' => '1111-2222-3333', 'units' => '40']]),
        'vtu.ng/wp-json/api/v2/tv'              => Http::response(['code' => 'success', 'data' => ['order_id' => 15]]),
    ], $routes));
}

function buy($test, string $uri, array $body, ?string $key = 'default')
{
    $key = $key === 'default' ? $test->key : $key;

    return $test->postJson($uri, $body, $key === null ? [] : ['Idempotency-Key' => $key]);
}

function plan(array $o = []): Product
{
    return Product::create(array_merge([
        'service' => 'data', 'provider' => 'mtn', 'vendor_code' => '2682', 'name' => '1GB Daily',
        'category' => 'daily', 'validity' => '1 day', 'price_kobo' => 35_000, 'active' => true,
    ], $o));
}

const AIRTIME = ['phone' => '08031234567', 'amount' => 200, 'network_id' => 'mtn'];

// ── Happy path ────────────────────────────────────────────────────────────

it('buys airtime: debits, calls the vendor with our request id, returns the result', function () {
    vtu();

    $response = buy($this, '/api/services/airtime', AIRTIME)
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.balance', '800.00')
        ->assertJsonPath('data.amount', '200.00');

    $purchase = Purchase::first();
    expect($purchase->status)->toBe(Purchase::STATUS_SUCCESS)
        ->and($response->json('data.reference'))->toBe($purchase->request_id)
        ->and($this->user->fresh()->balance_kobo)->toBe(80_000);

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/v2/airtime') && $r['request_id'] === $purchase->request_id && $r['amount'] === 200.0);
});

// ── Idempotency ───────────────────────────────────────────────────────────

it('requires an Idempotency-Key and touches nothing without one', function (?string $key) {
    vtu();

    buy($this, '/api/services/airtime', AIRTIME, $key)
        ->assertStatus(400)
        ->assertJsonPath('code', 'idempotency_key_required');

    expect(Purchase::count())->toBe(0)->and($this->user->fresh()->balance_kobo)->toBe(100_000);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/v2/airtime'));
})->with([
    'missing'       => [null],
    'too short'     => ['abc'],
    'bad characters' => ['key with spaces!!'],
]);

it('returns the original purchase for a retried request instead of buying twice', function () {
    vtu();

    $first  = buy($this, '/api/services/airtime', AIRTIME)->assertOk();
    $second = buy($this, '/api/services/airtime', AIRTIME)->assertOk()->assertHeader('Idempotency-Replayed', 'true');

    expect($second->json('data.reference'))->toBe($first->json('data.reference'))
        ->and(Purchase::count())->toBe(1)
        ->and($this->user->fresh()->balance_kobo)->toBe(80_000)
        ->and(Transaction::where('type', 'debit')->count())->toBe(1);

    Http::assertSentCount(2); // one token + one purchase, never a second purchase
});

it('rejects a reused Idempotency-Key for a different purchase', function () {
    vtu();

    buy($this, '/api/services/airtime', AIRTIME)->assertOk();
    buy($this, '/api/services/airtime', ['amount' => 500] + AIRTIME)->assertStatus(422);

    expect(Purchase::count())->toBe(1)->and($this->user->fresh()->balance_kobo)->toBe(80_000);
});

it('keeps Idempotency-Keys separate per user', function () {
    vtu();
    buy($this, '/api/services/airtime', AIRTIME)->assertOk();

    $other = User::factory()->create();
    WalletService::credit($other, 100_000, 'Seed', notify: false);
    Sanctum::actingAs($other);
    buy($this, '/api/services/airtime', AIRTIME)->assertOk();

    expect(Purchase::count())->toBe(2);
});

// ── Vendor outcomes ───────────────────────────────────────────────────────

it('refunds when the vendor definitively rejects the purchase', function () {
    vtu(['vtu.ng/wp-json/api/v2/airtime' => Http::response(['code' => 'failure', 'message' => 'Network unavailable'])]);

    buy($this, '/api/services/airtime', AIRTIME)
        ->assertStatus(400)
        ->assertJsonPath('success', false)
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('message', 'Network unavailable');

    $purchase = Purchase::first();
    expect($purchase->status)->toBe(Purchase::STATUS_FAILED)
        ->and($purchase->refund_transaction_id)->not->toBeNull()
        ->and($this->user->fresh()->balance_kobo)->toBe(100_000)
        ->and(Transaction::find($purchase->debit_transaction_id)->status)->toBe('reversed');
});

it('does NOT refund when the vendor times out: the order stays pending', function () {
    vtu(['vtu.ng/wp-json/api/v2/airtime' => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);

    $response = buy($this, '/api/services/airtime', AIRTIME)
        ->assertStatus(202)
        ->assertJsonPath('success', true)
        ->assertJsonPath('status', 'pending');

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_PENDING)
        ->and($this->user->fresh()->balance_kobo)->toBe(80_000) // money held, not refunded
        ->and(Transaction::where('category', 'airtime_refund')->count())->toBe(0);

    // …and the customer can follow it up.
    $this->getJson('/api/purchases/' . $response->json('data.reference'))->assertStatus(202);
});

it('does NOT refund on a vendor 5xx with an empty body', function () {
    vtu(['vtu.ng/wp-json/api/v2/airtime' => Http::response('', 502)]);

    buy($this, '/api/services/airtime', AIRTIME)->assertStatus(202);

    expect($this->user->fresh()->balance_kobo)->toBe(80_000)
        ->and(Transaction::where('category', 'airtime_refund')->count())->toBe(0);
});

it('refunds when the vendor is unreachable at the network level', function () {
    vtu(['vtu.ng/wp-json/api/v2/airtime' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host: vtu.ng')]);

    buy($this, '/api/services/airtime', AIRTIME)->assertStatus(400);

    expect($this->user->fresh()->balance_kobo)->toBe(100_000);
});

it('returns 402 and never calls the vendor when the balance is too low', function () {
    vtu();

    buy($this, '/api/services/airtime', ['amount' => 5_000] + AIRTIME)
        ->assertStatus(402)
        ->assertJsonPath('message', 'Insufficient balance');

    expect(Purchase::first()->failure_reason)->toBe('insufficient_balance')
        ->and($this->user->fresh()->balance_kobo)->toBe(100_000);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/v2/airtime'));
});

// ── Amount limits ─────────────────────────────────────────────────────────

it('enforces amount limits and rejects negatives on every free-amount service', function (string $uri, array $payload, array $badAmounts) {
    vtu();

    foreach ($badAmounts as $amount) {
        buy($this, $uri, $payload + ['amount' => $amount], 'key-' . uniqid())->assertStatus(400);
    }

    expect(Purchase::count())->toBe(0)->and($this->user->fresh()->balance_kobo)->toBe(100_000);
})->with([
    'airtime'     => ['/api/services/airtime', ['phone' => '08031234567', 'network_id' => 'mtn'], [-5000, -1, 0, 10, 49.99, 100.999, 100_000]],
    'betting'     => ['/api/services/betting', ['customer_id' => '123', 'service_id' => 'Bet9ja'], [-1, 0, 5, 200_000]],
    'electricity' => ['/api/services/electricity', ['customer_id' => '123', 'service_id' => 'ikeja-electric', 'variation_id' => 'prepaid'], [-1, 0, 100, 200_000]],
    'tv renewal'  => ['/api/services/tv', ['customer_id' => '123', 'service_id' => 'dstv'], [-1, 0, 100, 200_000]],
]);

// ── Prices come from the server ───────────────────────────────────────────

it('charges the catalog price for data, whatever amount the client sends', function () {
    vtu();
    plan();

    buy($this, '/api/services/data', ['phone' => '08031234567', 'network_id' => 'mtn', 'variation_id' => '2682', 'amount' => 1])
        ->assertOk()
        ->assertJsonPath('data.amount', '350.00');

    expect($this->user->fresh()->balance_kobo)->toBe(65_000);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/v2/data') && $r['variation_id'] === 2682);
});

it('rejects unknown, inactive, or wrong-network data plans without charging', function (array $overrides, array $request) {
    vtu();
    plan($overrides);

    buy($this, '/api/services/data', $request + ['phone' => '08031234567', 'network_id' => 'mtn', 'variation_id' => '2682'])
        ->assertStatus(422);

    expect(Purchase::count())->toBe(0)->and($this->user->fresh()->balance_kobo)->toBe(100_000);
})->with([
    'unknown variation' => [[], ['variation_id' => '9999']],
    'inactive plan'     => [['active' => false], []],
    'plan of another network' => [['provider' => 'glo'], []],
]);

it('prices TV packages from the catalog and enforces account verification', function () {
    vtu();
    plan(['service' => 'tv', 'provider' => 'dstv', 'vendor_code' => '77', 'name' => 'DStv Compact', 'price_kobo' => 40_000]);

    buy($this, '/api/services/tv', ['customer_id' => '1234567890', 'service_id' => 'dstv', 'variation_id' => '77', 'subscription_type' => 'change', 'amount' => 1])
        ->assertOk()
        ->assertJsonPath('data.amount', '400.00');

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/v2/tv') && $r['variation_id'] === '77' && $r['amount'] === 400.0);
});

it('does not charge for TV when the account fails verification', function () {
    vtu(['vtu.ng/wp-json/api/v2/verify-customer' => Http::response(['code' => 'failure', 'message' => 'Invalid smartcard'])]);
    plan(['service' => 'tv', 'provider' => 'dstv', 'vendor_code' => '77', 'price_kobo' => 40_000]);

    buy($this, '/api/services/tv', ['customer_id' => '0000', 'service_id' => 'dstv', 'variation_id' => '77'])
        ->assertStatus(400)
        ->assertJsonPath('message', 'Invalid smartcard');

    expect(Purchase::count())->toBe(0)->and($this->user->fresh()->balance_kobo)->toBe(100_000);
});

it('does not charge for betting or electricity when verification fails', function (string $uri, array $payload) {
    vtu(['vtu.ng/wp-json/api/v2/verify-customer' => Http::response(['code' => 'failure', 'message' => 'Account not found'])]);

    buy($this, $uri, $payload + ['amount' => 1_000])->assertStatus(400);

    expect(Purchase::count())->toBe(0)->and($this->user->fresh()->balance_kobo)->toBe(100_000);
})->with([
    'betting'     => ['/api/services/betting', ['customer_id' => '123', 'service_id' => 'Bet9ja']],
    'electricity' => ['/api/services/electricity', ['customer_id' => '123', 'service_id' => 'ikeja-electric', 'variation_id' => 'prepaid']],
]);

// ── Tokens ────────────────────────────────────────────────────────────────

it('stores an electricity token encrypted and shows it only to its owner', function () {
    vtu();

    $response = buy($this, '/api/services/electricity', ['customer_id' => '123', 'service_id' => 'ikeja-electric', 'variation_id' => 'prepaid', 'amount' => 500])
        ->assertOk()
        ->assertJsonPath('data.token', '1111-2222-3333');

    $raw = DB::table('purchases')->value('token');
    expect($raw)->not->toContain('1111-2222-3333');

    $reference = $response->json('data.reference');
    $this->getJson("/api/purchases/{$reference}")->assertOk()->assertJsonPath('data.token', '1111-2222-3333');

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/purchases/{$reference}")->assertStatus(404);
});

it('never leaks internal columns in purchase responses', function () {
    vtu();

    $response = buy($this, '/api/services/airtime', AIRTIME)->assertOk();
    $body = json_encode($response->json());

    expect($body)->not->toContain('idempotency_key')->not->toContain('fingerprint')->not->toContain('amount_kobo');
});

// ── Operational controls ──────────────────────────────────────────────────

it('refuses a switched-off service and touches nothing', function () {
    vtu();
    config(['vtu.disabled_services' => ['airtime']]);

    buy($this, '/api/services/airtime', AIRTIME)->assertStatus(503);

    expect(Purchase::count())->toBe(0)->and($this->user->fresh()->balance_kobo)->toBe(100_000);
    Http::assertNothingSent();
});

it('enforces the daily spending limit but allows spending up to it', function () {
    vtu();
    config(['vtu.daily_limit_kobo' => 30_000]); // ₦300

    buy($this, '/api/services/airtime', ['amount' => 200] + AIRTIME, 'key-day-0001')->assertOk();
    buy($this, '/api/services/airtime', ['amount' => 150] + AIRTIME, 'key-day-0002')->assertStatus(422);
    buy($this, '/api/services/airtime', ['amount' => 100] + AIRTIME, 'key-day-0003')->assertOk();

    expect($this->user->fresh()->balance_kobo)->toBe(70_000);
});

it('counts orders that are still in flight against the daily limit', function () {
    vtu();
    config(['vtu.daily_limit_kobo' => 30_000]);

    // Another request of this user has created its order but not been charged yet.
    Purchase::create([
        'user_id' => $this->user->id, 'service' => 'airtime', 'provider' => 'mtn', 'customer_ref' => '0803',
        'amount_kobo' => 25_000, 'status' => Purchase::STATUS_CREATED, 'request_id' => 'ez_inflight1',
        'idempotency_key' => 'inflight-key-1', 'fingerprint' => 'x',
    ]);

    buy($this, '/api/services/airtime', ['amount' => 100] + AIRTIME, 'key-inflight-2')->assertStatus(422);
    expect($this->user->fresh()->balance_kobo)->toBe(100_000);
});

it('does not count failed purchases against the daily limit', function () {
    config(['vtu.daily_limit_kobo' => 30_000]);
    // Http::fake keeps the first matching stub, so script both answers in one sequence.
    vtu(['vtu.ng/wp-json/api/v2/airtime' => Http::sequence()
        ->push(['code' => 'failure', 'message' => 'down'])
        ->push(['code' => 'success', 'data' => ['order_id' => 1]])]);

    buy($this, '/api/services/airtime', ['amount' => 250] + AIRTIME, 'key-fail-0001')->assertStatus(400);
    buy($this, '/api/services/airtime', ['amount' => 250] + AIRTIME, 'key-fail-0002')->assertOk();
});

it('requires authentication', function () {
    $this->app['auth']->forgetGuards();
    $this->withHeaders([])->postJson('/api/services/airtime', AIRTIME, ['Idempotency-Key' => 'abcdefgh1'])->assertStatus(401);
});

// ── Products endpoint ─────────────────────────────────────────────────────

it('lists only active products, with naira prices and no internal fields', function () {
    plan();
    plan(['vendor_code' => '2683', 'name' => '2GB', 'price_kobo' => 60_000, 'list_price_kobo' => 70_000]);
    plan(['vendor_code' => '9', 'name' => 'Retired', 'active' => false]);
    plan(['provider' => 'glo', 'vendor_code' => '5', 'name' => 'Glo plan']);

    $response = $this->getJson('/api/products?service=data&provider=mtn')->assertOk();

    expect($response->json('products'))->toHaveCount(2)
        ->and(collect($response->json('products'))->pluck('name')->all())->toBe(['1GB Daily', '2GB'])
        ->and($response->json('products.0.price'))->toBe('350.00')
        ->and($response->json('products.1.list_price'))->toBe('700.00')
        ->and(json_encode($response->json()))->not->toContain('price_kobo');
});

it('validates the products query', function () {
    $this->getJson('/api/products')->assertStatus(422);
    $this->getJson('/api/products?service=bitcoin')->assertStatus(422);
});
