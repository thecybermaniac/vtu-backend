<?php

use App\Contracts\OtpGateway;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeOtpGateway;

beforeEach(function () {
    $this->otp = new FakeOtpGateway();
    $this->app->instance(OtpGateway::class, $this->otp);
});

function otpSend($test, string $phone, string $ip = '10.0.0.1')
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/send-phone-otp', ['phone' => $phone]);
}

function otpVerify($test, string $phone, string $code = '000000', string $ip = '10.0.0.1')
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/verify-phone-otp', ['phone' => $phone, 'code' => $code]);
}

// ── Sending costs money: SMS pumping, harassment ─────────────────────────

it('sends at most 3 codes to one number in 10 minutes, however it is written', function () {
    otpSend($this, '08031234567')->assertOk();
    otpSend($this, '+2348031234567')->assertOk();
    otpSend($this, '2348031234567')->assertOk();

    otpSend($this, '0803 123 4567')->assertStatus(429)->assertHeader('Retry-After');

    expect($this->otp->sentTo('+2348031234567'))->toBe(3);
});

it('allows another code once the window has passed', function () {
    foreach (range(1, 3) as $_) {
        otpSend($this, '08031234567');
    }
    otpSend($this, '08031234567')->assertStatus(429);

    $this->travel(11)->minutes();

    otpSend($this, '08031234567')->assertOk();
});

it('caps what one address can send in an hour, even to different numbers', function () {
    foreach (range(1, 10) as $i) {
        otpSend($this, '0803000' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), '10.4.4.4')->assertOk();
    }

    otpSend($this, '08031230000', '10.4.4.4')->assertStatus(429);
    otpSend($this, '08031230000', '10.5.5.5')->assertOk(); // another address is unaffected
});

it('applies the same limits to PIN-reset codes', function () {
    User::factory()->create(['phone' => '+2348031234567', 'password' => Hash::make('482915')]);

    foreach (range(1, 3) as $_) {
        $this->postJson('/api/auth/password/send-otp', ['phone' => '08031234567'])->assertOk();
    }

    $this->postJson('/api/auth/password/send-otp', ['phone' => '08031234567'])->assertStatus(429);
    expect($this->otp->sentTo('+2348031234567'))->toBe(3);
});

it('stops sending at the daily cap and raises a critical alert (SMS-pumping defence)', function () {
    config(['security.otp.daily_cap' => 2]);
    Log::spy();

    otpSend($this, '08031230001', '10.0.1.1')->assertOk();
    otpSend($this, '08031230002', '10.0.1.2')->assertOk();
    otpSend($this, '08031230003', '10.0.1.3')->assertStatus(503);

    expect($this->otp->sent)->toHaveCount(2);
    Log::shouldHaveReceived('critical')->once();
});

it('starts counting again the next day', function () {
    config(['security.otp.daily_cap' => 1]);
    otpSend($this, '08031230001', '10.0.1.1')->assertOk();
    otpSend($this, '08031230002', '10.0.1.2')->assertStatus(503);

    $this->travel(1)->days();

    otpSend($this, '08031230003', '10.0.1.3')->assertOk();
});

// ── Checking is the thing being guessed ──────────────────────────────────

it('allows 5 code checks per number in 10 minutes, then blocks, even with the right code', function () {
    otpSend($this, '08031234567')->assertOk();

    foreach (range(1, 5) as $_) {
        otpVerify($this, '08031234567', '999999')->assertStatus(400);
    }

    otpVerify($this, '08031234567', '123456')->assertStatus(429);
});

it('cannot be dodged by writing the number differently or changing nothing else', function () {
    foreach (['08031234567', '+2348031234567', '2348031234567', '8031234567', '0803 123 4567'] as $format) {
        otpVerify($this, $format)->assertStatus(400);
    }

    otpVerify($this, '+234 803 123 4567')->assertStatus(429);
});

it('caps checks per address too, across different numbers', function () {
    foreach (range(1, 30) as $i) {
        otpVerify($this, '0803111' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), '000000', '10.7.7.7');
    }

    otpVerify($this, '08039999999', '000000', '10.7.7.7')->assertStatus(429);
});

it('throttles the signed-in code routes per user', function () {
    $user = User::factory()->create(['phone' => '+2348031234567', 'password' => Hash::make('482915')]);
    $token = $this->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => '482915'])->assertOk()->json('token');

    foreach (range(1, 3) as $_) {
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/user/email/send-otp', ['email' => 'a@example.com', 'password' => '482915'])->assertOk();
    }

    app('auth')->forgetGuards();
    $this->withToken($token)->postJson('/api/user/email/send-otp', ['email' => 'a@example.com', 'password' => '482915'])->assertStatus(429);
});
