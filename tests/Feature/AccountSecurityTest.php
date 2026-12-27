<?php

use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

const SEC_PIN = '482915';

beforeEach(function () {
    $this->notifications = $this->mock(NotificationService::class);
    $this->notifications->shouldReceive('send')->andReturnNull();

    $this->user = User::factory()->create(['phone' => '+2348031234567', 'password' => Hash::make(SEC_PIN)]);
});

/** Sign in for real and return the token, as a separate "device". */
function secLogin($test, string $device = 'Pixel 8', string $ip = '10.0.0.1', string $phone = '08031234567', string $pin = SEC_PIN): string
{
    app('auth')->forgetGuards();

    return $test->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/auth/login', ['phone' => $phone, 'password' => $pin, 'device_name' => $device, 'platform' => 'android'])
        ->assertOk()->json('token');
}

function secAs($test, string $token, string $ip = '10.0.0.1')
{
    app('auth')->forgetGuards();

    return $test->withToken($token)->withServerVariables(['REMOTE_ADDR' => $ip]);
}

// ── Devices ───────────────────────────────────────────────────────────────

it('lists the devices signed in, marks the current one, and hides the last part of each address', function () {
    $pixel = secLogin($this, 'Pixel 8', '10.0.0.1');
    secLogin($this, 'iPhone 15', '41.58.7.200');

    $sessions = secAs($this, $pixel)->getJson('/api/user/sessions')->assertOk()->json('sessions');

    expect($sessions)->toHaveCount(2)
        ->and(collect($sessions)->where('is_current', true))->toHaveCount(1)
        ->and(collect($sessions)->firstWhere('is_current', true)['device_name'])->toBe('Pixel 8')
        ->and(collect($sessions)->pluck('ip_address')->all())->toContain('41.58.7.x')
        ->and(json_encode($sessions))->not->toContain('41.58.7.200');
});

it('shows a person only their own devices', function () {
    $mine = secLogin($this);
    $other = User::factory()->create(['phone' => '+2348077777777', 'password' => Hash::make(SEC_PIN)]);
    secLogin($this, 'Their phone', '10.9.9.9', '08077777777');

    expect(secAs($this, $mine)->getJson('/api/user/sessions')->json('sessions'))->toHaveCount(1);
});

it('signs another device out, and that device stops working at once', function () {
    $pixel = secLogin($this, 'Pixel 8');
    $iphone = secLogin($this, 'iPhone 15', '10.0.0.2');
    $iphoneSession = collect(secAs($this, $pixel)->getJson('/api/user/sessions')->json('sessions'))->firstWhere('device_name', 'iPhone 15');

    secAs($this, $pixel)->deleteJson("/api/user/sessions/{$iphoneSession['id']}")->assertOk();

    secAs($this, $iphone, '10.0.0.2')->getJson('/api/auth/me')->assertStatus(401);
    secAs($this, $pixel)->getJson('/api/auth/me')->assertOk();
});

it('will not sign out the current device through the "other device" route', function () {
    $pixel = secLogin($this);
    $id = secAs($this, $pixel)->getJson('/api/user/sessions')->json('sessions.0.id');

    secAs($this, $pixel)->deleteJson("/api/user/sessions/{$id}")->assertStatus(422);
    secAs($this, $pixel)->getJson('/api/auth/me')->assertOk();
});

it('cannot sign out someone else\'s device, even by guessing its id', function () {
    $mine = secLogin($this);
    User::factory()->create(['phone' => '+2348077777777', 'password' => Hash::make(SEC_PIN)]);
    $theirs = secLogin($this, 'Their phone', '10.9.9.9', '08077777777');
    $theirId = DB::table('user_sessions')->where('device_name', 'Their phone')->value('id');

    secAs($this, $mine)->deleteJson("/api/user/sessions/{$theirId}")->assertStatus(404);

    secAs($this, $theirs, '10.9.9.9')->getJson('/api/auth/me')->assertOk();
});

it('signs out every other device and keeps this one', function () {
    $pixel = secLogin($this, 'Pixel 8');
    $b = secLogin($this, 'B', '10.0.0.2');
    $c = secLogin($this, 'C', '10.0.0.3');

    secAs($this, $pixel)->postJson('/api/user/sessions/revoke-others')->assertOk()->assertJsonPath('devices', 2);

    secAs($this, $b, '10.0.0.2')->getJson('/api/auth/me')->assertStatus(401);
    secAs($this, $c, '10.0.0.3')->getJson('/api/auth/me')->assertStatus(401);
    secAs($this, $pixel)->getJson('/api/auth/me')->assertOk();
});

it('requires a login for every device route', function () {
    $this->getJson('/api/user/sessions')->assertStatus(401);
    $this->deleteJson('/api/user/sessions/1')->assertStatus(401);
    $this->postJson('/api/user/sessions/revoke-others')->assertStatus(401);
    $this->patchJson('/api/user/password', [])->assertStatus(401);
    $this->postJson('/api/auth/logout')->assertStatus(401);
});

// ── Changing the PIN ──────────────────────────────────────────────────────

it('changes the PIN: the new one works, the old one does not, other devices are signed out', function () {
    // Mockery matches in definition order, so the specific expectation goes first.
    $n = $this->mock(NotificationService::class);
    $n->shouldReceive('send')->withArgs(fn ($u, $title) => $title === 'Your PIN was changed')->once();
    $n->shouldReceive('send')->andReturnNull();
    $pixel = secLogin($this, 'Pixel 8');
    $other = secLogin($this, 'Other', '10.0.0.2');

    secAs($this, $pixel)->patchJson('/api/user/password', ['current_password' => SEC_PIN, 'password' => '907316'])->assertOk();

    secAs($this, $pixel)->getJson('/api/auth/me')->assertOk();
    secAs($this, $other, '10.0.0.2')->getJson('/api/auth/me')->assertStatus(401);
    $this->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => SEC_PIN])->assertStatus(401);
    $this->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => '907316'])->assertOk();
});

it('refuses to change the PIN without the right current one', function () {
    $pixel = secLogin($this);

    secAs($this, $pixel)->patchJson('/api/user/password', ['current_password' => '913746', 'password' => '907316'])
        ->assertStatus(403)->assertJsonPath('error', 'Your current PIN is incorrect.');

    expect(Hash::check(SEC_PIN, $this->user->fresh()->password))->toBeTrue();
});

it('counts wrong current-PIN guesses in the SAME lockout as login, so it cannot be used to keep guessing', function () {
    $pixel = secLogin($this);

    // 3 wrong at login (other IP) + 2 wrong here = 5 against the same phone and... per address.
    foreach (range(1, 3) as $_) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => '913746']);
    }
    foreach (range(1, 2) as $_) {
        secAs($this, $pixel)->patchJson('/api/user/password', ['current_password' => '913746', 'password' => '907316'])->assertStatus(403);
    }

    // Now locked everywhere: even the correct current PIN is refused.
    secAs($this, $pixel)->patchJson('/api/user/password', ['current_password' => SEC_PIN, 'password' => '907316'])->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->postJson('/api/auth/login', ['phone' => '08031234567', 'password' => SEC_PIN])->assertStatus(429);
});

it('rejects a new PIN that is weak, malformed, or the same as the current one', function (string $new, int $status) {
    $pixel = secLogin($this);

    secAs($this, $pixel)->patchJson('/api/user/password', ['current_password' => SEC_PIN, 'password' => $new])->assertStatus($status);

    expect(Hash::check(SEC_PIN, $this->user->fresh()->password))->toBeTrue();
})->with([['123456', 422], ['000000', 422], ['12345', 422], ['abcdef', 422], [SEC_PIN, 422]]);
