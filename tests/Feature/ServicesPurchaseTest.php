<?php

use App\Models\Transaction;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\WalletService;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->mock(NotificationService::class)->shouldReceive('send')->andReturnNull();

    $this->user = User::factory()->create();
    WalletService::credit($this->user, 100_000, 'Seed funding', notify: false); // ₦1,000
    Sanctum::actingAs($this->user);
});

function fakeVendor(array $airtime): void
{
    Http::fake([
        'vtu.ng/wp-json/jwt-auth/v1/token' => Http::response(['token' => 'jwt-token']),
        'vtu.ng/wp-json/api/v2/airtime'    => Http::response($airtime),
        'vtu.ng/wp-json/api/v2/verify-customer' => Http::response(['code' => 'success', 'data' => ['customer_name' => 'Test']]),
    ]);
}

it('debits the wallet when an airtime purchase succeeds', function () {
    fakeVendor(['code' => 'success', 'message' => 'ok', 'data' => ['network' => 'MTN', 'phone' => '08031234567', 'amount' => 200, 'order_id' => 55]]);

    $this->postJson('/api/services/airtime', ['phone' => '08031234567', 'amount' => 200, 'network_id' => 'mtn'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.balance', '800.00');

    expect($this->user->fresh()->balance_kobo)->toBe(80_000);
});

it('refunds the wallet when the vendor rejects the purchase', function () {
    fakeVendor(['code' => 'failure', 'message' => 'Service unavailable']);

    $this->postJson('/api/services/airtime', ['phone' => '08031234567', 'amount' => 200, 'network_id' => 'mtn'])
        ->assertStatus(400)
        ->assertJsonPath('success', false);

    expect($this->user->fresh()->balance_kobo)->toBe(100_000);

    $debit = Transaction::where('type', 'debit')->first();
    expect($debit->status)->toBe(Transaction::STATUS_REVERSED)
        ->and(Transaction::where('reverses_transaction_id', $debit->id)->exists())->toBeTrue();
});

it('returns 402 and moves nothing when the balance is too low', function () {
    fakeVendor(['code' => 'success', 'message' => 'ok', 'data' => []]);

    $this->postJson('/api/services/airtime', ['phone' => '08031234567', 'amount' => 5_000, 'network_id' => 'mtn'])
        ->assertStatus(402)
        ->assertJsonPath('message', 'Insufficient balance');

    expect($this->user->fresh()->balance_kobo)->toBe(100_000);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/v2/airtime'));
});

it('rejects negative and zero amounts on every service so they cannot mint money', function (string $uri, array $payload) {
    fakeVendor(['code' => 'success', 'message' => 'ok', 'data' => []]);

    foreach ([-5000, -1, 0] as $amount) {
        $this->postJson($uri, $payload + ['amount' => $amount])
            ->assertStatus(400)
            ->assertJsonPath('success', false);
    }

    expect($this->user->fresh()->balance_kobo)->toBe(100_000)
        ->and(Transaction::where('type', 'debit')->count())->toBe(0);
})->with([
    'airtime'     => ['/api/services/airtime', ['phone' => '08031234567', 'network_id' => 'mtn']],
    'data'        => ['/api/services/data', ['phone' => '08031234567', 'network_id' => 'mtn', 'variation_id' => 1]],
    'betting'     => ['/api/services/betting', ['customer_id' => '123', 'service_id' => 'Bet9ja']],
    'tv'          => ['/api/services/tv', ['customer_id' => '123', 'service_id' => 'dstv']],
    'electricity' => ['/api/services/electricity', [
        'customer_id' => '123', 'service_id' => 'ikeja-electric', 'variation_id' => 'prepaid',
    ]],
]);

it('rejects amounts with more than two decimal places', function () {
    fakeVendor(['code' => 'success', 'message' => 'ok', 'data' => []]);

    $this->postJson('/api/services/airtime', ['phone' => '08031234567', 'amount' => '100.999', 'network_id' => 'mtn'])
        ->assertStatus(400);

    expect($this->user->fresh()->balance_kobo)->toBe(100_000);
});

it('treats a non-balance failure during the debit as a server error, not a 402', function () {
    fakeVendor(['code' => 'success', 'message' => 'ok', 'data' => []]);
    config(['app.debug' => false]); // production behaviour: no exception text in the body

    // Break the ledger table so the debit fails for a reason other than balance.
    \Illuminate\Support\Facades\Schema::drop('transactions');

    $response = $this->postJson('/api/services/airtime', ['phone' => '08031234567', 'amount' => 200, 'network_id' => 'mtn']);

    expect($response->status())->toBe(500)
        ->and($response->getContent())->not->toContain('SQLSTATE')
        ->and($response->getContent())->not->toContain('transactions');

    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/v2/airtime'));
});
