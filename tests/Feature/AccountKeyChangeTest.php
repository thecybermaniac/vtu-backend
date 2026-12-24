<?php

use App\Contracts\OtpGateway;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Hash;
use Tests\Support\FakeOtpGateway;

beforeEach(function () {
    $this->otp = new FakeOtpGateway();
    $this->app->instance(OtpGateway::class, $this->otp);
    $this->mock(NotificationService::class)->shouldReceive('send')->andReturnNull();

    $this->user = User::factory()->create(['phone' => '+2348031234567', 'email' => 'owner@example.com', 'password' => Hash::make('482915')]);
    $this->token = keyLogin($this)->json('token');
});

function keyLogin($test, string $device = 'Pixel 8', string $ip = '10.0.0.1')
{
    app('auth')->forgetGuards();

    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => '482915', 'device_name' => $device]);
}

function keyAs($test, ?string $token = null, string $ip = '10.0.0.1')
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->withServerVariables(['REMOTE_ADDR' => $ip]);
}

// ── The attack: a stolen token, but not the PIN ──────────────────────────

it('cannot start a phone change with only a stolen token', function () {
    keyAs($this)->postJson('/api/user/phone/send-otp', ['phone' => '08099999999'])->assertStatus(422);        // PIN missing
    keyAs($this)->postJson('/api/user/phone/send-otp', ['phone' => '08099999999', 'password' => '913746'])->assertStatus(403); // PIN wrong

    expect($this->otp->sent)->toBe([]); // and no SMS was spent on the attacker's number
});

it('cannot finish a phone change with only a stolen token, even with a valid code for the new number', function () {
    // The attacker has a working code for their own number (they requested it some other way)...
    $this->otp->sent[] = ['+2348099999999', 'sms'];

    keyAs($this)->postJson('/api/user/phone/verify-otp', ['phone' => '08099999999', 'code' => '123456', 'password' => '913746'])->assertStatus(403);
    keyAs($this)->postJson('/api/user/phone/verify-otp', ['phone' => '08099999999', 'code' => '123456'])->assertStatus(422);

    expect($this->user->fresh()->phone)->toBe('+2348031234567');
});

it('cannot change the email with only a stolen token either', function () {
    keyAs($this)->postJson('/api/user/email/send-otp', ['email' => 'attacker@example.com'])->assertStatus(422);
    keyAs($this)->postJson('/api/user/email/send-otp', ['email' => 'attacker@example.com', 'password' => '913746'])->assertStatus(403);
    keyAs($this)->postJson('/api/user/email/verify-otp', ['email' => 'attacker@example.com', 'code' => '123456', 'password' => '913746'])->assertStatus(403);

    expect($this->user->fresh()->email)->toBe('owner@example.com')->and($this->otp->sent)->toBe([]);
});

it('cannot use these routes to guess the PIN: wrong guesses anywhere count toward ONE lockout', function () {
    // 3 wrong guesses through the phone-code route (its own limit is 3 per 10 minutes)...
    foreach (range(1, 3) as $_) {
        keyAs($this)->postJson('/api/user/phone/send-otp', ['phone' => '08099999999', 'password' => '913746'])->assertStatus(403);
    }
    // ...and 2 more through the change-PIN route.
    foreach (range(1, 2) as $_) {
        keyAs($this)->patchJson('/api/user/password', ['current_password' => '913746', 'password' => '907316'])->assertStatus(403);
    }

    // That is 5 against the same phone and address: the account is now locked everywhere,
    // and even the CORRECT PIN is refused, here and at login.
    keyAs($this)->postJson('/api/user/phone/verify-otp', ['phone' => '08099999999', 'code' => '123456', 'password' => '482915'])->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => '482915'])->assertStatus(429);
});

// ── The legitimate owner ──────────────────────────────────────────────────

it('changes the phone with the PIN and a code sent to the NEW number, then signs out other devices', function () {
    $other = keyLogin($this, 'Other', '10.0.0.2')->json('token');

    keyAs($this)->postJson('/api/user/phone/send-otp', ['phone' => '0809 999 9999', 'password' => '482915'])->assertOk();
    expect($this->otp->sent)->toBe([['+2348099999999', 'sms']]);

    keyAs($this)->postJson('/api/user/phone/verify-otp', ['phone' => '08099999999', 'code' => '123456', 'password' => '482915'])
        ->assertOk()->assertJsonPath('phone', '+2348099999999');

    expect($this->user->fresh()->phone)->toBe('+2348099999999');
    keyAs($this, $other, '10.0.0.2')->getJson('/api/auth/me')->assertStatus(401); // the stolen session is gone too
    keyAs($this)->getJson('/api/auth/me')->assertOk();                            // the owner's device stays signed in
});

it('changes the email the same way', function () {
    $other = keyLogin($this, 'Other', '10.0.0.2')->json('token');

    keyAs($this)->postJson('/api/user/email/send-otp', ['email' => 'new@example.com', 'password' => '482915'])->assertOk();
    keyAs($this)->postJson('/api/user/email/verify-otp', ['email' => 'new@example.com', 'code' => '123456', 'password' => '482915'])->assertOk();

    expect($this->user->fresh()->email)->toBe('new@example.com');
    keyAs($this, $other, '10.0.0.2')->getJson('/api/auth/me')->assertStatus(401);
});

it('sends the email code to the email channel', function () {
    keyAs($this)->postJson('/api/user/email/send-otp', ['email' => 'new@example.com', 'password' => '482915'])->assertOk();

    expect($this->otp->sent)->toBe([['new@example.com', 'email']]);
});

it('refuses a wrong code and changes nothing', function () {
    keyAs($this)->postJson('/api/user/phone/send-otp', ['phone' => '08099999999', 'password' => '482915'])->assertOk();

    keyAs($this)->postJson('/api/user/phone/verify-otp', ['phone' => '08099999999', 'code' => '000000', 'password' => '482915'])->assertStatus(400);

    expect($this->user->fresh()->phone)->toBe('+2348031234567');
});

it('will not move the account onto a number another account already has, in any format', function () {
    User::factory()->create(['phone' => '08077777777']); // stored in the old local format

    $r = keyAs($this)->postJson('/api/user/phone/send-otp', ['phone' => '+2348077777777', 'password' => '482915'])->assertStatus(422);

    expect($r->json('error'))->toBe('This phone number cannot be used.')->and($this->otp->sent)->toBe([]);
});

it('rejects a number that is not a valid Nigerian mobile', function () {
    keyAs($this)->postJson('/api/user/phone/send-otp', ['phone' => '12345', 'password' => '482915'])->assertStatus(422);
});

it('keeps the 30-day limit on changing the phone', function () {
    keyAs($this)->postJson('/api/user/phone/send-otp', ['phone' => '08099999999', 'password' => '482915'])->assertOk();
    keyAs($this)->postJson('/api/user/phone/verify-otp', ['phone' => '08099999999', 'code' => '123456', 'password' => '482915'])->assertOk();
    $token = keyLogin($this)->json('token'); // the change signed other devices out

    keyAs($this, $token)->postJson('/api/user/phone/send-otp', ['phone' => '08088888888', 'password' => '482915'])
        ->assertStatus(429)->assertJsonStructure(['days_remaining']);
});

it('reports a provider outage generically, without leaking its error', function () {
    $this->otp->failSend = true;
    $r = keyAs($this)->postJson('/api/user/phone/send-otp', ['phone' => '08099999999', 'password' => '482915'])->assertStatus(503);
    expect($r->getContent())->not->toContain('SK123')->not->toContain('detail');

    $this->otp->failSend = false;
    keyAs($this)->postJson('/api/user/phone/send-otp', ['phone' => '08099999999', 'password' => '482915']);
    $this->otp->failCheck = true;
    $r = keyAs($this)->postJson('/api/user/phone/verify-otp', ['phone' => '08099999999', 'code' => '123456', 'password' => '482915'])->assertStatus(503);
    expect($r->getContent())->not->toContain('SK123');
});

it('still lets ordinary profile routes work without Twilio being configured at all', function () {
    // The controller used to build a Twilio client in its constructor, so any route in it needed credentials.
    config(['services.twilio' => ['sid' => null, 'token' => null, 'verify_sid' => null]]);
    $this->app->forgetInstance(OtpGateway::class);
    $this->app->bind(OtpGateway::class, \App\Services\TwilioVerifyGateway::class);

    keyAs($this)->patchJson('/api/user/settings', ['settings' => ['theme' => 'dark']])->assertOk();
});
