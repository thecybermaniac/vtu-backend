<?php

use App\Models\Product;
use App\Models\Purchase;
use App\Models\Transaction;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PurchaseService;
use App\Services\WalletService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;

const WHSEC = 'whsec_test_secret';

beforeEach(function () {
    config(['services.vtu' => [
        'driver' => 'v1', 'api_key' => 'vtu_sk_test_abc', 'base_url' => 'https://api.vtu.ng/v1', 'webhook_secret' => WHSEC,
    ]]);
    Cache::flush();
    $this->notifications = $this->mock(NotificationService::class);
    $this->notifications->shouldReceive('send')->andReturnNull();

    $this->user = User::factory()->create();
    WalletService::credit($this->user, 1_000_000, 'Seed', notify: false); // ₦10,000
    Sanctum::actingAs($this->user);
    $this->key = 'idem-key-v1-0001';
});

function txBody(string $state, array $meta = [], string $ref = 'BILL2026V1'): array
{
    return ['message' => 'ok', 'transaction' => [
        'reference' => $ref, 'status' => ['value' => $state, 'is_final' => $state !== 'processing'], 'metadata' => $meta,
    ]];
}

function vtuV1(array $routes = []): void
{
    Http::fake(array_merge([
        'api.vtu.ng/v1/bills/airtime'     => Http::response(txBody('processing'), 201),
        'api.vtu.ng/v1/bills/data'        => Http::response(txBody('processing'), 201),
        'api.vtu.ng/v1/bills/electricity' => Http::response(txBody('processing'), 201),
        'api.vtu.ng/v1/bills/cable-tv'    => Http::response(txBody('processing'), 201),
        'api.vtu.ng/v1/bills/bet-funding' => Http::response(txBody('processing'), 201),
        'api.vtu.ng/v1/bills/electricity/verify-meter'  => Http::response(['verification' => ['customer_name' => 'JOHN DOE', 'minimum_purchase_amount' => 500]]),
        'api.vtu.ng/v1/bills/cable-tv/verify-smartcard' => Http::response(['verification' => ['customer_name' => 'JANE DOE']]),
        'api.vtu.ng/v1/bills/bet-funding/verify-account' => Http::response(['validation' => ['name' => 'JOHN BETTOR']]),
    ], $routes));
}

function buyV1($test, string $uri, array $body, ?string $key = 'default')
{
    $key = $key === 'default' ? $test->key : $key;

    return $test->postJson($uri, $body, $key === null ? [] : ['Idempotency-Key' => $key]);
}

function webhook($test, string $event, array $payload, ?string $sig = null, string $secret = WHSEC)
{
    $raw = json_encode($payload);

    return $test->call('POST', '/api/webhooks/vtu', [], [], [], [
        'CONTENT_TYPE'               => 'application/json',
        'HTTP_X_VTU_EVENT'           => $event,
        'HTTP_X_VTU_DELIVERY'        => 'delivery-1',
        'HTTP_X_VTU_SIGNATURE_256'   => $sig ?? hash_hmac('sha256', $raw, $secret),
    ], $raw);
}

function v1Product(array $o = []): Product
{
    return Product::create(array_merge([
        'source' => 'v1', 'service' => 'data', 'provider' => 'mtn', 'vendor_code' => 'mtn-1gb-350', 'name' => 'MTN 1GB Daily',
        'category' => 'daily', 'price_kobo' => 40_000, 'cost_kobo' => 35_000, 'active' => true,
    ], $o));
}

const V1_AIRTIME = ['phone' => '08031234567', 'amount' => 200, 'network_id' => 'mtn'];

// ── The normal asynchronous lifecycle ─────────────────────────────────────

it('answers "being processed" at once and remembers the vendor reference', function () {
    vtuV1();

    $response = buyV1($this, '/api/services/airtime', V1_AIRTIME)
        ->assertStatus(202)
        ->assertJsonPath('success', true)
        ->assertJsonPath('status', 'pending')
        ->assertJsonPath('data.balance', '9800.00');

    $p = Purchase::first();
    expect($p->status)->toBe(Purchase::STATUS_PENDING)
        ->and($p->vendor_reference)->toBe('BILL2026V1')
        ->and($this->user->fresh()->balance_kobo)->toBe(980_000)
        ->and(Transaction::where('category', 'airtime_refund')->count())->toBe(0);

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bills/airtime') && $r['network'] === 'mtn' && $r['amount'] === 200.0);
});

it('settles a pending order when a signed completed webhook arrives', function () {
    vtuV1(['api.vtu.ng/v1/transactions/*' => Http::response(txBody('completed', ['bill_type' => 'Airtime', 'phone_number' => '08031234567']))]);
    buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(202);
    $ref = Purchase::first()->request_id;

    webhook($this, 'transaction.completed', ['data' => ['reference' => 'BILL2026V1']])->assertOk()->assertJsonPath('status', 'ok');

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_SUCCESS)
        ->and($this->user->fresh()->balance_kobo)->toBe(980_000);

    $this->getJson("/api/purchases/{$ref}")->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('data.phone_number', '08031234567');
});

it('fetches the electricity token from the vendor after the webhook, since webhooks never carry it', function () {
    vtuV1(['api.vtu.ng/v1/transactions/*' => Http::response(txBody('completed', ['electricity_token' => '1111 2222 3333 4444 5555', 'electricity_units' => '45.0']))]);
    buyV1($this, '/api/services/electricity', ['customer_id' => '45012345678', 'service_id' => 'ikeja-electric', 'variation_id' => 'prepaid', 'amount' => 2000])->assertStatus(202);
    $ref = Purchase::first()->request_id;

    // The webhook payload has NO token and says "completed". We do not trust it for money.
    webhook($this, 'transaction.completed', ['data' => ['reference' => 'BILL2026V1', 'status' => 'completed']])->assertOk();

    $this->getJson("/api/purchases/{$ref}")->assertOk()->assertJsonPath('data.token', '1111 2222 3333 4444 5555');

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/purchases/{$ref}")->assertStatus(404);
});

it('refunds exactly once when the vendor reports failure, however often webhooks repeat', function () {
    vtuV1(['api.vtu.ng/v1/transactions/*' => Http::response(txBody('failed'))]);
    buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(202);

    foreach (['transaction.failed', 'transaction.refunded', 'transaction.failed'] as $event) {
        webhook($this, $event, ['data' => ['reference' => 'BILL2026V1']])->assertOk();
    }

    $p = Purchase::first();
    expect($p->status)->toBe(Purchase::STATUS_FAILED)
        ->and($p->refund_transaction_id)->not->toBeNull()
        ->and($this->user->fresh()->balance_kobo)->toBe(1_000_000)
        ->and(Transaction::where('category', 'airtime_refund')->count())->toBe(1);
});

it('pushes a notification when a pending order completes in the background', function () {
    $n = $this->mock(NotificationService::class);
    $n->shouldReceive('send')->withArgs(fn ($u, $title) => str_contains($title, 'successful'))->once();
    $n->shouldReceive('send')->andReturnNull();
    vtuV1(['api.vtu.ng/v1/transactions/*' => Http::response(txBody('completed'))]);
    buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(202);

    webhook($this, 'transaction.completed', ['data' => ['reference' => 'BILL2026V1']])->assertOk();
});

// ── Webhook security ──────────────────────────────────────────────────────

it('rejects forged, unsigned, and wrong-key webhooks without calling the vendor', function (?string $sig, string $secret) {
    vtuV1();
    buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(202);
    Http::fake(); // from here on, any vendor call would be recorded

    webhook($this, 'transaction.completed', ['data' => ['reference' => 'BILL2026V1']], $sig, $secret)->assertStatus(401);

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_PENDING);
    Http::assertNothingSent();
})->with([
    'garbage'    => ['deadbeef', WHSEC],
    'empty'      => ['', WHSEC],
    'wrong key'  => [null, 'attacker'],
]);

it('rejects every webhook when no secret is configured', function () {
    config(['services.vtu.webhook_secret' => '']);
    vtuV1();
    buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(202);

    webhook($this, 'transaction.completed', ['data' => ['reference' => 'BILL2026V1']], null, '')->assertStatus(401);
});

it('acknowledges but ignores unknown references and unrelated events', function () {
    vtuV1();
    buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(202);
    Http::fake();

    webhook($this, 'transaction.completed', ['data' => ['reference' => 'SOMEONE-ELSES']])->assertOk()->assertJsonPath('status', 'ignored');
    webhook($this, 'transaction.created', ['data' => ['reference' => 'BILL2026V1']])->assertOk()->assertJsonPath('status', 'ignored');

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_PENDING);
    Http::assertNothingSent();
});

it('finds the reference wherever the payload puts it', function (array $payload) {
    vtuV1(['api.vtu.ng/v1/transactions/*' => Http::response(txBody('completed'))]);
    buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(202);

    webhook($this, 'transaction.completed', $payload)->assertOk();

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_SUCCESS);
})->with([
    'data.reference'             => [['data' => ['reference' => 'BILL2026V1']]],
    'data.transaction.reference' => [['data' => ['transaction' => ['reference' => 'BILL2026V1']]]],
    'transaction.reference'      => [['transaction' => ['reference' => 'BILL2026V1']]],
    'top level reference'        => [['reference' => 'BILL2026V1']],
]);

// ── Failures the customer must not see in detail ─────────────────────────

it('refunds and shows a generic message when OUR vendor wallet is empty', function () {
    vtuV1(['api.vtu.ng/v1/bills/airtime' => Http::response(['error' => ['code' => 'insufficient_funds', 'message' => 'Wallet balance too low']], 422)]);
    Log::spy();

    $response = buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(400);

    expect($response->json('message'))->toBe('This service is temporarily unavailable. Please try again later.')
        ->and($response->getContent())->not->toContain('Wallet balance')
        ->and($this->user->fresh()->balance_kobo)->toBe(1_000_000);
    Log::shouldHaveReceived('critical')->once();
});

it('refunds when the vendor rejects the request itself', function () {
    vtuV1(['api.vtu.ng/v1/bills/airtime' => Http::response(['error' => ['code' => 'validation_failed', 'message' => 'The phone number is not valid for MTN']], 422)]);

    buyV1($this, '/api/services/airtime', V1_AIRTIME)
        ->assertStatus(400)
        ->assertJsonPath('message', 'The phone number is not valid for MTN');

    expect($this->user->fresh()->balance_kobo)->toBe(1_000_000);
});

// ── Timeouts: the idempotency key makes recovery safe ────────────────────

it('keeps a timed-out order pending, then recovers it by resubmitting with the same key', function () {
    vtuV1(['api.vtu.ng/v1/bills/airtime' => Http::sequence()
        ->pushResponse(fn () => throw new ConnectionException('cURL error 28: Operation timed out'))
        ->push(txBody('processing'), 201)]);

    buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(202);
    $p = Purchase::first();
    expect($p->status)->toBe(Purchase::STATUS_PENDING)->and($p->vendor_reference)->toBeNull()
        ->and($this->user->fresh()->balance_kobo)->toBe(980_000); // money held, not refunded

    // The vendor has no record of that key; the reconciler resubmits it.
    Http::fake([
        'api.vtu.ng/v1/transactions/*' => Http::response(['error' => ['code' => 'not_found', 'message' => 'x']], 404),
        'api.vtu.ng/v1/bills/airtime'  => Http::response(txBody('processing'), 201),
    ]);
    $p->update(['submitted_at' => now()->subMinutes(5), 'last_checked_at' => now()->subMinutes(5)]);

    app(PurchaseService::class)->reconcile();

    expect($p->fresh()->vendor_reference)->toBe('BILL2026V1')
        ->and($p->fresh()->status)->toBe(Purchase::STATUS_PENDING);
    Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->header('Idempotency-Key')[0] === app(\App\Services\VtuNgV1Gateway::class)->vendorKey($p));
});

// ── Catalog safety ────────────────────────────────────────────────────────

it('sells data from the v1 catalog at the server price and sends the vendor plan code', function () {
    vtuV1();
    v1Product();

    buyV1($this, '/api/services/data', ['phone' => '08031234567', 'network_id' => 'mtn', 'variation_id' => 'mtn-1gb-350', 'amount' => 1])
        ->assertStatus(202)
        ->assertJsonPath('data.amount', '400.00');

    expect($this->user->fresh()->balance_kobo)->toBe(960_000);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bills/data') && $r['variation_code'] === 'mtn-1gb-350' && ! array_key_exists('amount', $r->data()));
});

it('does not sell a plan imported for the old API when running on v1', function () {
    vtuV1();
    v1Product(['source' => 'v2', 'vendor_code' => '2682']); // a numeric legacy id

    buyV1($this, '/api/services/data', ['phone' => '08031234567', 'network_id' => 'mtn', 'variation_id' => '2682'])->assertStatus(422);

    expect(Purchase::count())->toBe(0)->and($this->user->fresh()->balance_kobo)->toBe(1_000_000);
});

it('refuses to sell a plan priced below what the vendor charges', function () {
    vtuV1();
    v1Product(['price_kobo' => 30_000, 'cost_kobo' => 35_000]);

    buyV1($this, '/api/services/data', ['phone' => '08031234567', 'network_id' => 'mtn', 'variation_id' => 'mtn-1gb-350'])->assertStatus(422);

    expect(Purchase::count())->toBe(0);
});

// ── Verification + services ──────────────────────────────────────────────

it('enforces the DisCo minimum reported by meter verification', function () {
    vtuV1(['api.vtu.ng/v1/bills/electricity/verify-meter' => Http::response(['verification' => ['customer_name' => 'JOHN DOE', 'minimum_purchase_amount' => 1500]])]);
    config(['vtu.amount_limits_kobo.electricity.min' => 50_000]);

    buyV1($this, '/api/services/electricity', ['customer_id' => '45012345678', 'service_id' => 'ikeja-electric', 'variation_id' => 'prepaid', 'amount' => 1000])
        ->assertStatus(400)
        ->assertJsonPath('message', 'The minimum purchase for this meter is ₦1,500.00.');

    expect(Purchase::count())->toBe(0)->and($this->user->fresh()->balance_kobo)->toBe(1_000_000);
});

it('does not charge when the account cannot be verified', function (string $uri, array $body, string $verifyUrl) {
    vtuV1([$verifyUrl => Http::response(['error' => ['code' => 'meter_cannot_vend', 'message' => 'Account not recognised']], 422)]);

    buyV1($this, $uri, $body)->assertStatus(400)->assertJsonPath('message', 'Account not recognised');

    expect(Purchase::count())->toBe(0)->and($this->user->fresh()->balance_kobo)->toBe(1_000_000);
})->with([
    'electricity' => ['/api/services/electricity', ['customer_id' => '1', 'service_id' => 'ikeja-electric', 'variation_id' => 'prepaid', 'amount' => 1000], 'api.vtu.ng/v1/bills/electricity/verify-meter'],
    'tv'          => ['/api/services/tv', ['customer_id' => '1', 'service_id' => 'dstv', 'amount' => 1000], 'api.vtu.ng/v1/bills/cable-tv/verify-smartcard'],
    'betting'     => ['/api/services/betting', ['customer_id' => '1', 'service_id' => 'Bet9ja', 'amount' => 1000], 'api.vtu.ng/v1/bills/bet-funding/verify-account'],
]);

it('sends a TV package as a change and a plain renewal as a renew', function () {
    vtuV1();
    v1Product(['service' => 'tv', 'provider' => 'dstv', 'vendor_code' => 'dstv-compact', 'name' => 'Padi', 'price_kobo' => 300_000, 'cost_kobo' => 280_000]);

    buyV1($this, '/api/services/tv', ['customer_id' => '7012345678', 'service_id' => 'dstv', 'variation_id' => 'dstv-compact'], 'idem-key-tv-0001')->assertStatus(202);
    buyV1($this, '/api/services/tv', ['customer_id' => '7012345678', 'service_id' => 'dstv', 'amount' => 5000], 'idem-key-tv-0002')->assertStatus(202);

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bills/cable-tv') && $r['subscription_type'] === 'change' && $r['variation_code'] === 'dstv-compact' && ! array_key_exists('amount', $r->data()));
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bills/cable-tv') && $r['subscription_type'] === 'renew' && $r['amount'] === 5000.0 && ! array_key_exists('variation_code', $r->data()));
});

it('serves the stand-alone verification endpoint for every account type', function () {
    vtuV1();

    $this->postJson('/api/services/verify-customer', ['customer_id' => '45012345678', 'service_id' => 'ikeja-electric', 'variation_id' => 'prepaid'])
        ->assertOk()->assertJsonPath('data.name', 'JOHN DOE')->assertJsonPath('data.minimum_amount', '500.00');
    $this->postJson('/api/services/verify-customer', ['customer_id' => '7012345678', 'service_id' => 'dstv'])
        ->assertOk()->assertJsonPath('data.customer_name', 'JANE DOE');
    $this->postJson('/api/services/verify-customer', ['customer_id' => '1', 'service_id' => 'Bet9ja'])
        ->assertOk()->assertJsonPath('data.name', 'JOHN BETTOR');
    $this->postJson('/api/services/verify-customer', ['customer_id' => '1', 'service_id' => 'atlantis'])->assertStatus(422);
});

it('reports a verification outage as 502, not as a verified account', function () {
    vtuV1(['api.vtu.ng/v1/bills/cable-tv/verify-smartcard' => Http::response('', 503)]);

    $this->postJson('/api/services/verify-customer', ['customer_id' => '7012345678', 'service_id' => 'dstv'])->assertStatus(502);
});

it('keeps idempotent retries safe on the new API too', function () {
    vtuV1();

    $first = buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(202);
    $second = buyV1($this, '/api/services/airtime', V1_AIRTIME)->assertStatus(202)->assertHeader('Idempotency-Replayed', 'true');

    expect($second->json('data.reference'))->toBe($first->json('data.reference'))
        ->and(Purchase::count())->toBe(1)
        ->and($this->user->fresh()->balance_kobo)->toBe(980_000);
});
