<?php

use App\Contracts\OtpGateway;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\FakeOtpGateway;

beforeEach(function () {
    $this->otp = new FakeOtpGateway();
    $this->app->instance(OtpGateway::class, $this->otp);
    $this->notifications = $this->mock(NotificationService::class);
    $this->notifications->shouldReceive('send')->andReturnNull();

    $this->user = User::factory()->create(['phone' => '+2348031234567', 'password' => Hash::make('482915')]);
});

function resetPin($test, array $o = [])
{
    return $test->postJson('/api/auth/password/reset', $o + ['phone' => '08031234567', 'code' => '123456', 'password' => '907316']);
}

it('sends a code to a registered number', function () {
    $this->postJson('/api/auth/password/send-otp', ['phone' => '0803 123 4567'])->assertOk();

    expect($this->otp->sent)->toBe([['+2348031234567', 'sms']]);
});

it('answers the same for an unknown number and sends nothing', function () {
    $known = $this->postJson('/api/auth/password/send-otp', ['phone' => '08031234567']);
    $unknown = $this->postJson('/api/auth/password/send-otp', ['phone' => '08099999999']);

    expect($unknown->status())->toBe($known->status())->and($unknown->json())->toBe($known->json())
        ->and($this->otp->sentTo('+2348099999999'))->toBe(0);
});

it('resets the PIN with the right code, signs out every device, and lifts any lockout', function () {
    $n = $this->mock(NotificationService::class);
    $n->shouldReceive('send')->withArgs(fn ($u, $title) => $title === 'Your PIN was changed')->once();
    $n->shouldReceive('send')->andReturnNull();

    // Two devices are signed in, and the account has been hammered into a lockout.
    $a = $this->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => '482915'])->json('token');
    foreach (range(1, 5) as $_) {
        $this->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => '913746']);
    }
    $this->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => '482915'])->assertStatus(429);

    $this->postJson('/api/auth/password/send-otp', ['phone' => '08031234567']);
    resetPin($this)->assertOk();

    expect(DB::table('personal_access_tokens')->count())->toBe(0);
    app('auth')->forgetGuards();
    $this->withToken($a)->getJson('/api/auth/me')->assertStatus(401);
    // The lock is gone for the real owner, and only the new PIN works.
    $this->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => '482915'])->assertStatus(401);
    $this->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => '907316'])->assertOk();
});

it('refuses a wrong code and changes nothing', function () {
    $this->postJson('/api/auth/password/send-otp', ['phone' => '08031234567']);

    resetPin($this, ['code' => '999999'])->assertStatus(400)->assertJsonPath('error', 'Invalid or expired code.');

    expect(Hash::check('482915', $this->user->fresh()->password))->toBeTrue();
});

it('cannot reset a number that was never sent a code, and never asks the provider', function () {
    resetPin($this)->assertStatus(400); // known number, but no code requested
    resetPin($this, ['phone' => '08099999999'])->assertStatus(400); // unknown number: same answer

    expect(Hash::check('482915', $this->user->fresh()->password))->toBeTrue();
    expect(collect($this->otp->checks)->pluck(0)->all())->not->toContain('+2348099999999');
});

it('rejects a weak or malformed new PIN even with a valid code', function (string $pin) {
    $this->postJson('/api/auth/password/send-otp', ['phone' => '08031234567']);

    resetPin($this, ['password' => $pin])->assertStatus(422);

    expect(Hash::check('482915', $this->user->fresh()->password))->toBeTrue();
})->with(['123456', '000000', '12345', 'abcdef']);

it('reports a provider outage generically, without leaking its error', function () {
    $this->otp->failSend = true;
    $r = $this->postJson('/api/auth/password/send-otp', ['phone' => '08031234567'])->assertStatus(503);
    expect($r->getContent())->not->toContain('SK123');

    $this->otp->failSend = false;
    $this->postJson('/api/auth/password/send-otp', ['phone' => '08031234567']);
    $this->otp->failCheck = true;
    $r = resetPin($this)->assertStatus(503);
    expect($r->getContent())->not->toContain('SK123');
});

it('does not need a login, since the person has forgotten the PIN', function () {
    $this->postJson('/api/auth/password/send-otp', ['phone' => '08031234567'])->assertOk();
    resetPin($this)->assertOk();
});
