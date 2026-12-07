<?php

use App\Models\User;
use App\Services\NotificationService;
use App\Services\WalletService;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->mock(NotificationService::class)->shouldReceive('send')->andReturnNull();
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user);
});

it('has no endpoint that lets a client set or add to its own balance', function (string $method, string $uri) {
    $this->json($method, $uri, ['amount' => 1_000_000, 'balance' => 1_000_000, 'balance_kobo' => 100_000_000])
        ->assertStatus(404);

    expect($this->user->fresh()->balance_kobo)->toBe(0);
})->with([
    ['PATCH', '/api/user/balance'],
    ['POST',  '/api/user/balance'],
]);

it('has no endpoint that lets a client grant itself points', function () {
    $this->patchJson('/api/user/points', ['points' => 1_000_000])->assertStatus(404);

    expect($this->user->fresh()->points)->toBe(0);
});

it('cannot change balance or points through the settings endpoint', function () {
    $this->patchJson('/api/user/settings', [
        'settings'     => ['balance_kobo' => 99_999_999, 'points' => 99_999],
        'balance_kobo' => 99_999_999,
        'points'       => 99_999,
    ])->assertStatus(200);

    expect($this->user->fresh()->balance_kobo)->toBe(0)
        ->and($this->user->fresh()->points)->toBe(0);
});

it('still exposes the balance as a naira decimal string to the app', function () {
    WalletService::credit($this->user, 150_050, 'Seed', notify: false);

    $this->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('user.balance', '1500.50');

    $this->getJson('/api/user/session')
        ->assertOk()
        ->assertJsonPath('user.balance', '1500.50')
        ->assertJsonMissingPath('user.balance_kobo');
});

it('exposes transactions with naira amounts and no kobo or idempotency fields', function () {
    WalletService::credit($this->user, 150_050, 'Seed', notify: false, idempotencyKey: 'secret-key');

    $this->getJson('/api/transactions')
        ->assertOk()
        ->assertJsonPath('data.0.amount', '1500.50')
        ->assertJsonPath('data.0.balance_after', '1500.50')
        ->assertJsonMissingPath('data.0.amount_kobo')
        ->assertJsonMissingPath('data.0.idempotency_key');
});
