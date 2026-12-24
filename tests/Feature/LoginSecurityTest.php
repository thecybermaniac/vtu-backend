<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

const PIN = '482915';
const WRONG = '913746';

beforeEach(function () {
    $this->user = User::factory()->create(['phone' => '+2348031234567', 'password' => Hash::make(PIN)]);
});

function loginAs($test, string $phone, string $pin, string $ip = '10.0.0.1')
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/login', [
        'phone' => $phone, 'password' => $pin, 'device_name' => 'Pixel 8', 'platform' => 'android',
    ]);
}

// ── Basics ────────────────────────────────────────────────────────────────

it('signs in with the number written any common way', function (string $phone) {
    loginAs($this, $phone, PIN)->assertOk()->assertJsonStructure(['token', 'login_preference', 'user' => ['id', 'phone']]);
})->with(['08031234567', '+2348031234567', '2348031234567', '0803 123 4567']);

it('gives a wrong PIN and an unknown number the same answer', function () {
    $wrong = loginAs($this, '08031234567', WRONG);
    $unknown = loginAs($this, '08099999999', WRONG);

    expect($wrong->status())->toBe(401)->and($unknown->status())->toBe(401)
        ->and($wrong->json())->toBe($unknown->json())
        ->and($wrong->json('error'))->toBe('Invalid credentials');
});

it('signs in an account that was created with the old local phone format, and tidies the number', function () {
    $this->user->update(['phone' => '08031234567']);

    loginAs($this, '+2348031234567', PIN)->assertOk();

    expect($this->user->fresh()->phone)->toBe('+2348031234567');
});

// ── Brute force: the 6-digit PIN is only as safe as the number of guesses allowed ──

it('locks after 5 wrong guesses, and then refuses even the CORRECT PIN', function () {
    foreach (range(1, 5) as $_) {
        loginAs($this, '08031234567', WRONG)->assertStatus(401);
    }

    $locked = loginAs($this, '08031234567', PIN)->assertStatus(429);

    expect($locked->json('retry_after'))->toBeGreaterThan(0)->toBeLessThanOrEqual(900)
        ->and($locked->headers->get('Retry-After'))->toBe((string) $locked->json('retry_after'))
        ->and($locked->json('error'))->toContain('Try again in');
});

it('says the same thing to a wrong and a right guess while locked, so a lock cannot be probed', function () {
    foreach (range(1, 5) as $_) {
        loginAs($this, '08031234567', WRONG);
    }

    expect(loginAs($this, '08031234567', WRONG)->status())->toBe(429)
        ->and(loginAs($this, '08031234567', PIN)->status())->toBe(429);
});

it('locks unknown numbers too, so the lock does not reveal which numbers have accounts', function () {
    foreach (range(1, 5) as $_) {
        loginAs($this, '08099999999', WRONG)->assertStatus(401);
    }

    loginAs($this, '08099999999', WRONG)->assertStatus(429);
});

it('lets the lock expire', function () {
    foreach (range(1, 5) as $_) {
        loginAs($this, '08031234567', WRONG);
    }
    loginAs($this, '08031234567', PIN)->assertStatus(429);

    $this->travel(16)->minutes();

    loginAs($this, '08031234567', PIN)->assertOk();
});

it('cannot be dodged by writing the number differently', function () {
    loginAs($this, '08031234567', WRONG);
    loginAs($this, '+2348031234567', WRONG);
    loginAs($this, '2348031234567', WRONG);
    loginAs($this, '0803 123 4567', WRONG);
    loginAs($this, '8031234567', WRONG);

    loginAs($this, '+234 803 123 4567', PIN)->assertStatus(429);
});

it('stops a botnet: 10 wrong guesses from 10 different addresses lock the number for everyone', function () {
    foreach (range(1, 10) as $i) {
        loginAs($this, '08031234567', WRONG, "10.1.0.{$i}")->assertStatus(401); // never 5 from one address
    }

    loginAs($this, '08031234567', PIN, '10.9.9.9')->assertStatus(429);
});

it('stops password spraying: one address trying many numbers is blocked', function () {
    foreach (range(1, 30) as $i) {
        loginAs($this, '0809000' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), WRONG, '10.2.2.2');
    }

    // A fresh number, from the same address, with the right PIN:
    loginAs($this, '08031234567', PIN, '10.2.2.2')->assertStatus(429);
    // ...but the real owner elsewhere is fine.
    loginAs($this, '08031234567', PIN, '10.3.3.3')->assertOk();
});

it('forgets earlier mistakes once the right PIN is entered', function () {
    foreach (range(1, 4) as $_) {
        loginAs($this, '08031234567', WRONG);
    }
    loginAs($this, '08031234567', PIN)->assertOk();

    // Four more wrong guesses would have been a lock without that reset.
    foreach (range(1, 4) as $_) {
        loginAs($this, '08031234567', WRONG)->assertStatus(401);
    }
});

it('does not let one person\'s failures lock out an unrelated number', function () {
    foreach (range(1, 5) as $_) {
        loginAs($this, '08031234567', WRONG);
    }
    $other = User::factory()->create(['phone' => '+2348077777777', 'password' => Hash::make(PIN)]);

    loginAs($this, '08077777777', PIN, '10.8.8.8')->assertOk();
});

it('does not count successful logins against the limit', function () {
    foreach (range(1, 10) as $_) {
        loginAs($this, '08031234567', PIN)->assertOk();
    }
});

// ── Login tokens ──────────────────────────────────────────────────────────

it('issues tokens that expire', function () {
    loginAs($this, '08031234567', PIN)->assertOk();

    $token = DB::table('personal_access_tokens')->first();

    expect($token->expires_at)->not->toBeNull()
        ->and(\Illuminate\Support\Carbon::parse($token->expires_at)->between(now()->addDays(29), now()->addDays(31)))->toBeTrue();
});

it('stops accepting a token after it expires', function () {
    $token = loginAs($this, '08031234567', PIN)->json('token');

    $this->travel(29)->days();
    $this->withToken($token)->getJson('/api/auth/me')->assertOk();
    $this->app['auth']->forgetGuards(); // a real second request starts with no cached user

    $this->travel(2)->days();
    $this->withToken($token)->getJson('/api/auth/me')->assertStatus(401);
});

it('signs out: the token stops working and its device row disappears', function () {
    $token = loginAs($this, '08031234567', PIN)->json('token');
    expect(DB::table('user_sessions')->count())->toBe(1);

    $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
    $this->app['auth']->forgetGuards();

    $this->withToken($token)->getJson('/api/auth/me')->assertStatus(401);
    expect(DB::table('user_sessions')->count())->toBe(0)->and(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('rate limits a flood of login requests regardless of outcome', function () {
    foreach (range(1, 30) as $_) {
        loginAs($this, '08031234567', PIN, '10.5.5.5');
    }

    loginAs($this, '08031234567', PIN, '10.5.5.5')->assertStatus(429);
});

it('keeps lockout state out of the response for a successful login', function () {
    $response = loginAs($this, '08031234567', PIN)->assertOk();

    expect(json_encode($response->json()))->not->toContain('retry_after')->not->toContain('password');
});
