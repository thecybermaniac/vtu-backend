<?php

use App\Contracts\OtpGateway;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeOtpGateway;

beforeEach(function () {
    $this->otp = new FakeOtpGateway();
    $this->app->instance(OtpGateway::class, $this->otp);
});

const PHONE_LOCAL = '08031234567';
const PHONE_E164  = '+2348031234567';

/** The legitimate journey: send a code, check it, get the signup token. */
function verifiedSignupToken($test, string $phone = PHONE_LOCAL): string
{
    $test->postJson('/api/auth/send-phone-otp', ['phone' => $phone])->assertOk();

    return $test->postJson('/api/auth/verify-phone-otp', ['phone' => $phone, 'code' => '123456'])
        ->assertOk()
        ->json('signup_token');
}

function signup($test, array $override = [])
{
    return $test->postJson('/api/auth/complete-signup', $override + [
        'phone' => PHONE_LOCAL, 'password' => '482915', 'device_name' => 'Pixel', 'platform' => 'android',
    ]);
}

// ── Step 1: sending a code ────────────────────────────────────────────────

it('sends a real code to the number in canonical form', function () {
    $this->postJson('/api/auth/send-phone-otp', ['phone' => '0803 123 4567'])
        ->assertOk()
        ->assertJsonPath('message', 'If this number can be registered, a code is on its way.');

    expect($this->otp->sent)->toBe([[PHONE_E164, 'sms']]);
});

it('answers identically for a registered number, and sends it nothing (no way to discover who has an account)', function () {
    User::factory()->create(['phone' => PHONE_LOCAL]); // stored in the old local format

    $new = $this->postJson('/api/auth/send-phone-otp', ['phone' => '08099999999']);
    $registered = $this->postJson('/api/auth/send-phone-otp', ['phone' => '+2348031234567']);

    expect($registered->status())->toBe($new->status())
        ->and($registered->json())->toBe($new->json())
        ->and($this->otp->sentTo(PHONE_E164))->toBe(0)
        ->and($this->otp->sentTo('+2348099999999'))->toBe(1);
});

it('rejects a number that is not Nigerian mobile', function (string $phone) {
    $this->postJson('/api/auth/send-phone-otp', ['phone' => $phone])->assertStatus(422);

    expect($this->otp->sent)->toBe([]);
})->with(['abc', '12345', '+14155552671']);

it('reports a provider outage as a generic 503 without leaking its error', function () {
    $this->otp->failSend = true;

    $response = $this->postJson('/api/auth/send-phone-otp', ['phone' => PHONE_LOCAL])->assertStatus(503);

    expect($response->getContent())->not->toContain('SK123')->not->toContain('internal detail');
});

// ── Step 2: checking the code ─────────────────────────────────────────────

it('hands the verified person a secret token and stores only its hash', function () {
    $token = verifiedSignupToken($this);

    $row = DB::table('phone_verifications')->where('phone', PHONE_E164)->first();

    expect($token)->toHaveLength(64)
        ->and($row->signup_token_hash)->toBe(hash('sha256', $token))
        ->and($row->signup_token_hash)->not->toBe($token)
        ->and($row->expires_at)->not->toBeNull();
});

it('no longer accepts "any code": a number that was never sent one cannot be verified', function () {
    // This is the old mock behaviour: verify without ever owning the number.
    $this->postJson('/api/auth/verify-phone-otp', ['phone' => '08077777777', 'code' => '000000'])->assertStatus(400);
    $this->postJson('/api/auth/verify-phone-otp', ['phone' => '08077777777', 'code' => '123456'])->assertStatus(400);

    expect(DB::table('phone_verifications')->count())->toBe(0);
});

it('rejects a wrong code', function () {
    $this->postJson('/api/auth/send-phone-otp', ['phone' => PHONE_LOCAL]);

    $this->postJson('/api/auth/verify-phone-otp', ['phone' => PHONE_LOCAL, 'code' => '999999'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'Invalid or expired code.');

    expect(DB::table('phone_verifications')->count())->toBe(0);
});

it('treats a registered number exactly like a wrong code and never asks the provider', function () {
    User::factory()->create(['phone' => PHONE_E164]);

    $this->postJson('/api/auth/verify-phone-otp', ['phone' => PHONE_LOCAL, 'code' => '123456'])->assertStatus(400);

    expect($this->otp->checks)->toBe([]);
});

it('reports a provider outage while checking as a generic 503', function () {
    $this->postJson('/api/auth/send-phone-otp', ['phone' => PHONE_LOCAL]);
    $this->otp->failCheck = true;

    $response = $this->postJson('/api/auth/verify-phone-otp', ['phone' => PHONE_LOCAL, 'code' => '123456'])->assertStatus(503);

    expect($response->getContent())->not->toContain('SK123');
});

// ── Step 3: creating the account ──────────────────────────────────────────

it('creates the account, in canonical phone form, and the returned token works', function () {
    $token = verifiedSignupToken($this);

    $login = signup($this, ['signup_token' => $token])->assertStatus(201)->json('token');

    expect(User::first()->phone)->toBe(PHONE_E164);
    $this->withToken($login)->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.phone', PHONE_E164);
});

it('cannot take over someone else\'s number: knowing the phone is no longer enough', function () {
    // The attack: skip the OTP entirely and register the victim's number.
    signup($this, ['phone' => '08055555555', 'signup_token' => str_repeat('a', 64)])->assertStatus(400);
    signup($this, ['phone' => '08055555555', 'signup_token' => 'short'])->assertStatus(422);
    signup($this, ['phone' => '08055555555'])->assertStatus(422); // the old two-field request

    expect(User::count())->toBe(0);
});

it('cannot finish a signup someone else verified, even knowing the number', function () {
    verifiedSignupToken($this); // the real owner verifies, then wanders off

    // An attacker who knows the number but not the token:
    signup($this, ['signup_token' => str_repeat('b', 64)])->assertStatus(400);

    expect(User::count())->toBe(0);
});

it('lets a verification be used once', function () {
    $token = verifiedSignupToken($this);

    signup($this, ['signup_token' => $token])->assertStatus(201);
    signup($this, ['signup_token' => $token, 'password' => '907316'])->assertStatus(400);

    expect(User::count())->toBe(1);
});

it('rejects a verification that has expired', function () {
    $token = verifiedSignupToken($this);

    $this->travel(16)->minutes();

    signup($this, ['signup_token' => $token])->assertStatus(400);
    expect(User::count())->toBe(0);
});

it('rejects a token that belongs to a different number', function () {
    $token = verifiedSignupToken($this, PHONE_LOCAL);
    $this->postJson('/api/auth/send-phone-otp', ['phone' => '08099999999']);
    $this->postJson('/api/auth/verify-phone-otp', ['phone' => '08099999999', 'code' => '123456']);

    signup($this, ['phone' => '08099999999', 'signup_token' => $token])->assertStatus(400);

    expect(User::count())->toBe(0);
});

it('rejects predictable PINs and malformed PINs', function (string $pin, int $status) {
    $token = verifiedSignupToken($this);

    signup($this, ['signup_token' => $token, 'password' => $pin])->assertStatus($status);

    expect(User::count())->toBe(0);
})->with([
    ['123456', 422], ['000000', 422], ['121212', 422], ['654321', 422],   // weak
    ['48291', 422], ['4829155', 422], ['48291a', 422],                    // malformed
]);

it('does not let one person register the same number twice by writing it differently', function () {
    $token = verifiedSignupToken($this, PHONE_LOCAL);
    signup($this, ['signup_token' => $token])->assertStatus(201);

    // Same number, other formats: it is already registered, so no code is even sent.
    $this->postJson('/api/auth/send-phone-otp', ['phone' => '+2348031234567']);
    $this->postJson('/api/auth/verify-phone-otp', ['phone' => '2348031234567', 'code' => '123456'])->assertStatus(400);

    expect(User::count())->toBe(1);
});

it('never echoes internal error text when signup fails', function () {
    $token = verifiedSignupToken($this);
    DB::statement('DROP TABLE user_sessions'); // make the final step fail for an internal reason

    $response = signup($this, ['signup_token' => $token])->assertStatus(500);

    expect($response->getContent())->not->toContain('user_sessions')->not->toContain('SQLSTATE')->not->toContain('detail')
        ->and($response->json('error'))->toContain('Your account was created');
    // (No follow-up query here: on PostgreSQL the deliberately broken table aborts the test's own transaction.)
});
