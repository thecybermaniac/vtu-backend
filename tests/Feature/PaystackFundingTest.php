<?php

use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\DepositService;
use App\Services\NotificationService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

const PAYSTACK_SECRET = 'sk_test_secret_for_tests';

beforeEach(function () {
    config(['services.paystack.secret' => PAYSTACK_SECRET]);
    $this->mock(NotificationService::class)->shouldReceive('send')->andReturnNull();
    $this->user = User::factory()->create();
});

/** A pending ₦5,000 deposit owned by $user. */
function pendingDeposit(User $user, int $kobo = 500_000, string $purpose = Deposit::PURPOSE_FUNDING): Deposit
{
    return app(DepositService::class)->start($user, $kobo, $purpose);
}

/** What Paystack sends/returns for a transaction. */
function paystackTx(Deposit $d, array $override = []): array
{
    return array_merge([
        'reference'        => $d->reference,
        'status'           => 'success',
        'amount'           => (int) $d->amount_kobo,
        'currency'         => 'NGN',
        'channel'          => 'card',
        'paid_at'          => '2026-12-07T10:00:00.000Z',
        'gateway_response' => 'Successful',
    ], $override);
}

function cardAuth(array $override = []): array
{
    return array_merge([
        'authorization_code' => 'AUTH_abc123',
        'bank' => 'TEST BANK', 'card_type' => 'visa ', 'brand' => 'visa',
        'last4' => '4081', 'exp_month' => '12', 'exp_year' => '2030',
        'signature' => 'SIG_x', 'reusable' => true,
    ], $override);
}

function postWebhook($test, array $payload, ?string $signature = null, string $secret = PAYSTACK_SECRET)
{
    $raw = json_encode($payload);
    $signature ??= hash_hmac('sha512', $raw, $secret);

    return $test->call('POST', '/api/webhooks/paystack', [], [], [], [
        'CONTENT_TYPE'              => 'application/json',
        'HTTP_X_PAYSTACK_SIGNATURE' => $signature,
    ], $raw);
}

function chargeSuccess(Deposit $d, array $override = []): array
{
    return ['event' => 'charge.success', 'data' => paystackTx($d, $override)];
}

// ── Webhook ───────────────────────────────────────────────────────────────

it('credits the wallet from a correctly signed charge.success', function () {
    $deposit = pendingDeposit($this->user);

    postWebhook($this, chargeSuccess($deposit))->assertOk();

    expect($this->user->fresh()->balance_kobo)->toBe(500_000)
        ->and($deposit->fresh()->status)->toBe(Deposit::STATUS_SUCCESS)
        ->and($deposit->fresh()->credited_at)->not->toBeNull()
        ->and(Transaction::where('category', 'wallet_funding')->count())->toBe(1);
});

it('credits only once when the same webhook is delivered repeatedly', function () {
    $deposit = pendingDeposit($this->user);

    foreach (range(1, 4) as $_) {
        postWebhook($this, chargeSuccess($deposit))->assertOk();
    }

    expect($this->user->fresh()->balance_kobo)->toBe(500_000)
        ->and(Transaction::where('user_id', $this->user->id)->count())->toBe(1);
});

it('rejects a webhook with a forged, missing or wrong-key signature', function (?string $signature, string $secret) {
    $deposit = pendingDeposit($this->user);

    postWebhook($this, chargeSuccess($deposit), $signature, $secret)->assertStatus(401);

    expect($this->user->fresh()->balance_kobo)->toBe(0)
        ->and($deposit->fresh()->status)->toBe(Deposit::STATUS_PENDING);
})->with([
    'garbage signature' => ['not-a-real-signature', PAYSTACK_SECRET],
    'empty signature'   => ['', PAYSTACK_SECRET],
    'signed with other key' => [null, 'attacker-key'],
]);

it('rejects every webhook when the secret is not configured', function () {
    config(['services.paystack.secret' => '']);
    $deposit = pendingDeposit($this->user);

    // An attacker can compute a valid HMAC for an empty key.
    postWebhook($this, chargeSuccess($deposit), null, '')->assertStatus(401);

    expect($this->user->fresh()->balance_kobo)->toBe(0);
});

it('does not credit when the paid amount differs from what we requested', function () {
    $deposit = pendingDeposit($this->user, 500_000);

    postWebhook($this, chargeSuccess($deposit, ['amount' => 5_000]))->assertOk(); // paid ₦50, not ₦5,000

    expect($this->user->fresh()->balance_kobo)->toBe(0)
        ->and($deposit->fresh()->status)->toBe(Deposit::STATUS_FAILED);
});

it('does not credit a payment made in another currency', function () {
    $deposit = pendingDeposit($this->user);

    postWebhook($this, chargeSuccess($deposit, ['currency' => 'USD']))->assertOk();

    expect($this->user->fresh()->balance_kobo)->toBe(0)
        ->and($deposit->fresh()->status)->toBe(Deposit::STATUS_FAILED);
});

it('credits our recorded amount and ignores metadata in the webhook', function () {
    $deposit = pendingDeposit($this->user, 500_000);
    $payload = chargeSuccess($deposit);
    $payload['data']['metadata'] = ['userId' => User::factory()->create()->id, 'amount' => 99_999_900];

    postWebhook($this, $payload)->assertOk();

    expect($this->user->fresh()->balance_kobo)->toBe(500_000);
});

it('acknowledges but ignores unknown references and other events', function () {
    $deposit = pendingDeposit($this->user);

    postWebhook($this, ['event' => 'charge.success', 'data' => ['reference' => 'not-ours', 'status' => 'success', 'amount' => 1, 'currency' => 'NGN']])->assertOk();
    postWebhook($this, ['event' => 'transfer.success', 'data' => paystackTx($deposit)])->assertOk();

    expect($this->user->fresh()->balance_kobo)->toBe(0)
        ->and($deposit->fresh()->status)->toBe(Deposit::STATUS_PENDING);
});

it('saves the card from Paystack data on a card_link charge and credits it back', function () {
    $deposit = pendingDeposit($this->user, 5_000, Deposit::PURPOSE_CARD_LINK);
    $payload = chargeSuccess($deposit);
    $payload['data']['authorization'] = cardAuth();

    postWebhook($this, $payload)->assertOk();

    $card = $this->user->cards()->first();
    expect($this->user->fresh()->balance_kobo)->toBe(5_000)
        ->and($card->authorization_code)->toBe('AUTH_abc123')
        ->and($card->last4)->toBe('4081')
        ->and($card->is_default)->toBeTrue()
        ->and($deposit->fresh()->user_card_id)->toBe($card->id)
        ->and(Transaction::where('category', 'card_link')->count())->toBe(1);
});

it('does not save a card Paystack marks as non-reusable', function () {
    $deposit = pendingDeposit($this->user, 5_000, Deposit::PURPOSE_CARD_LINK);
    $payload = chargeSuccess($deposit);
    $payload['data']['authorization'] = cardAuth(['reusable' => false]);

    postWebhook($this, $payload)->assertOk();

    expect($this->user->cards()->count())->toBe(0)
        ->and($this->user->fresh()->balance_kobo)->toBe(5_000);
});

// ── Initialize ────────────────────────────────────────────────────────────

it('starts a payment with a server-generated reference and the amount in kobo', function () {
    Sanctum::actingAs($this->user);
    Http::fake(['api.paystack.co/transaction/initialize' => Http::response([
        'status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'reference' => 'x'],
    ])]);

    $response = $this->postJson('/api/paystack/initialize', ['amount' => '5000', 'mode' => 'deposit'])
        ->assertOk()
        ->assertJsonPath('success', true);

    $deposit = Deposit::first();
    expect($deposit->status)->toBe(Deposit::STATUS_PENDING)
        ->and($deposit->amount_kobo)->toBe(500_000)
        ->and($deposit->reference)->toStartWith('dep_')
        ->and($response->json('reference'))->toBe($deposit->reference);

    Http::assertSent(fn ($r) => $r['amount'] === 500_000
        && $r['reference'] === $deposit->reference
        && $r['currency'] === 'NGN'
        && $r['email'] === $this->user->email);
});

it('rejects funding amounts outside the limits or with bad precision', function (mixed $amount) {
    Sanctum::actingAs($this->user);
    Http::fake();

    $this->postJson('/api/paystack/initialize', ['amount' => $amount, 'mode' => 'deposit'])
        ->assertStatus(422)
        ->assertJsonPath('success', false);

    expect(Deposit::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'below minimum'  => [50],
    'zero'           => [0],
    'negative'       => [-1000],
    'above maximum'  => [600_000],
    'three decimals' => ['1000.123'],
    'text'           => ['lots'],
]);

it('requires an amount for a normal deposit', function () {
    Sanctum::actingAs($this->user);

    $this->postJson('/api/paystack/initialize', ['mode' => 'deposit'])->assertStatus(422);
    expect(Deposit::count())->toBe(0);
});

it('uses the server-set amount for card linking and restricts to the card channel', function () {
    Sanctum::actingAs($this->user);
    Http::fake(['api.paystack.co/transaction/initialize' => Http::response([
        'status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc'],
    ])]);

    $this->postJson('/api/paystack/initialize', ['mode' => 'card_link', 'amount' => 999_999])->assertOk();

    expect(Deposit::first()->amount_kobo)->toBe(5_000)
        ->and(Deposit::first()->purpose)->toBe(Deposit::PURPOSE_CARD_LINK);

    Http::assertSent(fn ($r) => $r['amount'] === 5_000 && $r['channels'] === ['card']);
});

it('asks for an email before starting a payment', function () {
    $this->user->forceFill(['email' => null])->save();
    Sanctum::actingAs($this->user);
    Http::fake();

    $this->postJson('/api/paystack/initialize', ['amount' => 1000, 'mode' => 'deposit'])->assertStatus(422);

    expect(Deposit::count())->toBe(0);
    Http::assertNothingSent();
});

it('fails safely, without leaking details, when Paystack cannot start the payment', function () {
    Sanctum::actingAs($this->user);
    Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => false, 'message' => 'Invalid key sk_live_SECRET'], 401)]);

    $response = $this->postJson('/api/paystack/initialize', ['amount' => 1000, 'mode' => 'deposit'])
        ->assertStatus(502);

    expect($response->getContent())->not->toContain('sk_live')
        ->and(Deposit::first()->status)->toBe(Deposit::STATUS_FAILED);
});

it('requires authentication to start a payment', function () {
    $this->postJson('/api/paystack/initialize', ['amount' => 1000])->assertStatus(401);
});

// ── Verify ────────────────────────────────────────────────────────────────

it('settles a pending deposit by asking Paystack, and never credits twice', function () {
    Sanctum::actingAs($this->user);
    $deposit = pendingDeposit($this->user);
    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTx($deposit)])]);

    $this->postJson('/api/paystack/verify', ['reference' => $deposit->reference])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('transaction.amount', 5000)
        ->assertJsonPath('balance', '5000.00');
    $this->postJson('/api/paystack/verify', ['reference' => $deposit->reference])->assertOk();

    expect($this->user->fresh()->balance_kobo)->toBe(500_000)
        ->and(Transaction::where('user_id', $this->user->id)->count())->toBe(1);
});

it('ignores any amount the client sends to verify', function () {
    Sanctum::actingAs($this->user);
    $deposit = pendingDeposit($this->user, 500_000);
    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTx($deposit)])]);

    $this->postJson('/api/paystack/verify', ['reference' => $deposit->reference, 'amount' => 99_999_999, 'balance' => 99_999_999])->assertOk();

    expect($this->user->fresh()->balance_kobo)->toBe(500_000);
});

it('will not verify or credit another user\'s deposit', function () {
    $other = User::factory()->create();
    $theirs = pendingDeposit($other);
    Sanctum::actingAs($this->user);
    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTx($theirs)])]);

    $this->postJson('/api/paystack/verify', ['reference' => $theirs->reference])->assertStatus(404);

    expect($this->user->fresh()->balance_kobo)->toBe(0)
        ->and($other->fresh()->balance_kobo)->toBe(0);
    Http::assertNothingSent();
});

it('does not credit a deposit Paystack reports as failed', function () {
    Sanctum::actingAs($this->user);
    $deposit = pendingDeposit($this->user);
    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTx($deposit, ['status' => 'failed', 'gateway_response' => 'Declined'])])]);

    $this->postJson('/api/paystack/verify', ['reference' => $deposit->reference])
        ->assertStatus(402)
        ->assertJsonPath('message', 'Declined');

    expect($this->user->fresh()->balance_kobo)->toBe(0)
        ->and($deposit->fresh()->status)->toBe(Deposit::STATUS_FAILED);
});

it('reports a still-processing payment as pending, not an error', function () {
    Sanctum::actingAs($this->user);
    $deposit = pendingDeposit($this->user);
    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTx($deposit, ['status' => 'ongoing'])])]);

    $this->postJson('/api/paystack/verify', ['reference' => $deposit->reference])
        ->assertStatus(202)
        ->assertJsonPath('status', 'pending');

    expect($this->user->fresh()->balance_kobo)->toBe(0);
});

it('stays pending, not 500, when Paystack is unreachable during verify', function () {
    Sanctum::actingAs($this->user);
    $deposit = pendingDeposit($this->user);
    Http::fake(['api.paystack.co/*' => fn () => throw new ConnectionException('timeout')]);

    $this->postJson('/api/paystack/verify', ['reference' => $deposit->reference])->assertStatus(202);

    expect($deposit->fresh()->status)->toBe(Deposit::STATUS_PENDING);
});

it('credits once when the webhook and verify both settle the same deposit', function () {
    Sanctum::actingAs($this->user);
    $deposit = pendingDeposit($this->user);
    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTx($deposit)])]);

    postWebhook($this, chargeSuccess($deposit))->assertOk();
    $this->postJson('/api/paystack/verify', ['reference' => $deposit->reference])->assertOk();
    postWebhook($this, chargeSuccess($deposit))->assertOk();

    expect($this->user->fresh()->balance_kobo)->toBe(500_000)
        ->and(Transaction::where('user_id', $this->user->id)->count())->toBe(1);
});

// ── Saved-card charge ─────────────────────────────────────────────────────

function savedCard(User $user, string $code = 'AUTH_abc123')
{
    return $user->cards()->create([
        'authorization_code' => $code, 'last4' => '4081', 'exp_month' => '12', 'exp_year' => '2030',
        'reusable' => true, 'is_default' => true,
    ]);
}

it('charges the caller\'s own saved card and credits the wallet', function () {
    Sanctum::actingAs($this->user);
    savedCard($this->user);
    Http::fake(['api.paystack.co/transaction/charge_authorization' => function ($request) {
        return Http::response(['status' => true, 'data' => [
            'reference' => $request['reference'], 'status' => 'success', 'amount' => $request['amount'],
            'currency' => 'NGN', 'channel' => 'card', 'gateway_response' => 'Approved',
        ]]);
    }]);

    $this->postJson('/api/paystack/charge', ['authorization_code' => 'AUTH_abc123', 'amount' => 2500])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('balance', '2500.00');

    expect($this->user->fresh()->balance_kobo)->toBe(250_000);
});

it('refuses to charge a card that is not the caller\'s', function () {
    $victim = User::factory()->create();
    savedCard($victim, 'AUTH_victim');
    Sanctum::actingAs($this->user);
    Http::fake();

    $this->postJson('/api/paystack/charge', ['authorization_code' => 'AUTH_victim', 'amount' => 2500])->assertStatus(404);

    expect(Deposit::count())->toBe(0);
    Http::assertNothingSent();
});

it('returns the 2FA challenge without crediting when the card needs extra verification', function () {
    Sanctum::actingAs($this->user);
    savedCard($this->user);
    Http::fake(['api.paystack.co/transaction/charge_authorization' => Http::response(['status' => true, 'data' => [
        'paused' => true, 'authorization_url' => 'https://checkout.paystack.com/challenge', 'status' => 'pending',
    ]])]);

    $this->postJson('/api/paystack/charge', ['authorization_code' => 'AUTH_abc123', 'amount' => 2500])
        ->assertOk()
        ->assertJsonPath('requires_action', true)
        ->assertJsonPath('authorization_url', 'https://checkout.paystack.com/challenge');

    expect($this->user->fresh()->balance_kobo)->toBe(0)
        ->and(Deposit::first()->status)->toBe(Deposit::STATUS_PENDING);
});

it('does not credit a declined saved-card charge', function () {
    Sanctum::actingAs($this->user);
    savedCard($this->user);
    Http::fake(['api.paystack.co/transaction/charge_authorization' => Http::response(['status' => true, 'data' => [
        'status' => 'failed', 'gateway_response' => 'Insufficient Funds',
    ]])]);

    $this->postJson('/api/paystack/charge', ['authorization_code' => 'AUTH_abc123', 'amount' => 2500])
        ->assertStatus(402)
        ->assertJsonPath('message', 'Insufficient Funds');

    expect($this->user->fresh()->balance_kobo)->toBe(0);
});

it('leaves the deposit pending when the charge outcome is unknown', function () {
    Sanctum::actingAs($this->user);
    savedCard($this->user);
    Http::fake(['api.paystack.co/*' => fn () => throw new ConnectionException('timeout')]);

    $this->postJson('/api/paystack/charge', ['authorization_code' => 'AUTH_abc123', 'amount' => 2500])->assertStatus(502);

    expect(Deposit::first()->status)->toBe(Deposit::STATUS_PENDING)
        ->and($this->user->fresh()->balance_kobo)->toBe(0);

    // …and a late webhook still settles it, exactly once.
    postWebhook($this, chargeSuccess(Deposit::first()))->assertOk();
    postWebhook($this, chargeSuccess(Deposit::first()))->assertOk();
    expect($this->user->fresh()->balance_kobo)->toBe(250_000);
});

it('enforces funding limits on saved-card charges too', function () {
    Sanctum::actingAs($this->user);
    savedCard($this->user);
    Http::fake();

    $this->postJson('/api/paystack/charge', ['authorization_code' => 'AUTH_abc123', 'amount' => 600_000])->assertStatus(422);
    $this->postJson('/api/paystack/charge', ['authorization_code' => 'AUTH_abc123', 'amount' => -5])->assertStatus(400); // malformed → 400, as this endpoint always did

    Http::assertNothingSent();
});
