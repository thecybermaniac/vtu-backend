<?php

use App\Models\Purchase;
use App\Models\Transaction;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\WalletService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

const SBX_SECRET = 'whsec_sandbox_test';

beforeEach(function () {
    Cache::flush();
    $this->mock(NotificationService::class)->shouldReceive('send')->andReturnNull();

    $this->host = 'sandbox';
    config(['services.vtu' => [
        'driver' => 'v1', 'api_key' => 'vtu_sk_test_x', 'base_url' => 'https://sandbox.vtu.ng/v1', 'webhook_secret' => SBX_SECRET,
    ]]);

    $this->user = User::factory()->create();
    WalletService::credit($this->user, 1_000_000, 'Seed', notify: false); // ₦10,000
    Sanctum::actingAs($this->user);
});

/** Buy ₦200 airtime through the real endpoint; the vendor answers `processing` with the given reference. */
function sbxBuy($test, string $reference = 'SBXAAAA1111', string $host = 'sandbox.vtu.ng', string $key = 'sbx-idem-key-001')
{
    Http::swap(new \Illuminate\Http\Client\Factory()); // Http::fake keeps the FIRST matching stub
    Http::fake([
        "{$host}/v1/bills/airtime" => Http::response(['message' => 'ok', 'transaction' => [
            'reference' => $reference, 'status' => ['value' => 'processing', 'is_final' => false], 'metadata' => [],
        ]], 201),
    ]);

    return $test->postJson('/api/services/airtime', ['phone' => '08031234567', 'amount' => 200, 'network_id' => 'mtn'], ['Idempotency-Key' => $key]);
}

function sbxHook($test, string $event, array $payload, ?string $secret = SBX_SECRET)
{
    $raw = json_encode($payload);

    return $test->call('POST', '/api/webhooks/vtu', [], [], [], [
        'CONTENT_TYPE'             => 'application/json',
        'HTTP_X_VTU_EVENT'         => $event,
        'HTTP_X_VTU_SIGNATURE_256' => hash_hmac('sha256', $raw, $secret),
    ], $raw);
}

// ── Sandbox: the signed event is the only place the outcome appears ───────

it('settles a sandbox order from a signed completed event, with no vendor lookup (there is nothing to look up)', function () {
    sbxBuy($this)->assertStatus(202);
    Http::fake(); // from here, any vendor call would be recorded

    sbxHook($this, 'transaction.completed', ['data' => ['reference' => 'SBXAAAA1111']])->assertOk();

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_SUCCESS)
        ->and($this->user->fresh()->balance_kobo)->toBe(980_000);
    Http::assertNothingSent();
});

it('refunds a sandbox order exactly once on the failed + refunded pair the sandbox sends for ...0000', function () {
    sbxBuy($this)->assertStatus(202);

    sbxHook($this, 'transaction.failed', ['data' => ['reference' => 'SBXAAAA1111']])->assertOk();
    sbxHook($this, 'transaction.refunded', ['data' => ['reference' => 'SBXAAAA1111']])->assertOk();

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_FAILED)
        ->and($this->user->fresh()->balance_kobo)->toBe(1_000_000)
        ->and(Transaction::where('category', 'airtime_refund')->count())->toBe(1);
});

it('leaves a sandbox order untouched when no webhook arrives (the ...9999 case)', function () {
    sbxBuy($this)->assertStatus(202);

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_PENDING);
});

it('still rejects forged and unsigned sandbox webhooks', function () {
    sbxBuy($this)->assertStatus(202);

    sbxHook($this, 'transaction.completed', ['data' => ['reference' => 'SBXAAAA1111']], 'attacker')->assertStatus(401);

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_PENDING);
});

it('ignores an event for an order that is already final', function () {
    sbxBuy($this)->assertStatus(202);
    sbxHook($this, 'transaction.completed', ['data' => ['reference' => 'SBXAAAA1111']])->assertOk();

    sbxHook($this, 'transaction.failed', ['data' => ['reference' => 'SBXAAAA1111']])->assertOk(); // late and contradictory

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_SUCCESS)
        ->and($this->user->fresh()->balance_kobo)->toBe(980_000);
});

// ── Live: the payload is never what money is settled on ──────────────────

it('does NOT trust the event on the live API: a webhook that claims "completed" settles nothing if the vendor says otherwise', function () {
    config(['services.vtu.base_url' => 'https://api.vtu.ng/v1', 'services.vtu.api_key' => 'vtu_sk_live_x']);
    sbxBuy($this, 'LIVEREF0001', 'api.vtu.ng', 'live-idem-key-01')->assertStatus(202);
    Http::fake(['api.vtu.ng/v1/transactions/*' => Http::response(['transaction' => ['reference' => 'LIVEREF0001', 'status' => ['value' => 'processing', 'is_final' => false], 'metadata' => []]])]);

    sbxHook($this, 'transaction.completed', ['data' => ['reference' => 'LIVEREF0001', 'status' => 'completed']])->assertOk();

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_PENDING);
    Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/transactions/LIVEREF0001'));
});

// ── Finding the order whatever the payload looks like ────────────────────

it('finds the order wherever the reference sits in the payload', function (array $payload) {
    sbxBuy($this)->assertStatus(202);

    sbxHook($this, 'transaction.completed', $payload)->assertOk();

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_SUCCESS);
})->with([
    'data.reference'         => [['data' => ['reference' => 'SBXAAAA1111']]],
    'deeply nested'          => [['event' => 'x', 'payload' => ['items' => [['meta' => ['ref' => 'SBXAAAA1111']]]]]],
    'alongside other fields' => [['id' => 'delivery-9', 'type' => 'bill_payment', 'amount' => 200, 'transaction_ref' => 'SBXAAAA1111']],
]);

it('does not match an order on an unrelated string', function () {
    sbxBuy($this)->assertStatus(202);

    sbxHook($this, 'transaction.completed', ['data' => ['reference' => 'SBXZZZZ9999', 'note' => 'SBXAAAA111']])->assertOk(); // near misses

    expect(Purchase::first()->status)->toBe(Purchase::STATUS_PENDING);
});

it('only settles the order the webhook is about, not another customer\'s', function () {
    sbxBuy($this, 'SBXAAAA1111', 'sandbox.vtu.ng', 'sbx-idem-key-001')->assertStatus(202);
    $other = User::factory()->create();
    WalletService::credit($other, 1_000_000, 'Seed', notify: false);
    Sanctum::actingAs($other);
    sbxBuy($this, 'SBXBBBB2222', 'sandbox.vtu.ng', 'sbx-idem-key-002')->assertStatus(202);

    sbxHook($this, 'transaction.completed', ['data' => ['reference' => 'SBXBBBB2222']])->assertOk();

    expect(Purchase::where('vendor_reference', 'SBXAAAA1111')->first()->status)->toBe(Purchase::STATUS_PENDING)
        ->and(Purchase::where('vendor_reference', 'SBXBBBB2222')->first()->status)->toBe(Purchase::STATUS_SUCCESS);
});
