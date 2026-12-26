<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    config(['app.name' => 'uTill', 'services.otp.driver' => 'infobip', 'services.infobip' => [
        'base_url' => 'https://test.api.infobip.com', 'api_key' => 'sk_secret_key_123', 'application_id' => null,
        'sms_message_id' => null, 'email_message_id' => null, 'sender_id' => null, 'pin_ttl_minutes' => 10, 'number_lookup' => false,
    ]]);
});

function runSetup(array $opts = []): array
{
    $exit = Artisan::call('infobip:setup', $opts);

    return [$exit, Artisan::output()];
}

it('creates the application and the SMS template with safe settings, and prints the ids', function () {
    Http::fake([
        'test.api.infobip.com/2fa/2/applications' => Http::response(['applicationId' => 'APP-NEW', 'name' => 'uTill verification', 'enabled' => true], 201),
        'test.api.infobip.com/2fa/2/applications/APP-NEW/messages' => Http::response(['messageId' => 'MSG-NEW', 'pinType' => 'NUMERIC', 'pinLength' => 6], 201),
    ]);

    [$exit, $out] = runSetup(['--sender' => 'uTill']);

    expect($exit)->toBe(0)
        ->and($out)->toContain('INFOBIP_2FA_APPLICATION_ID=APP-NEW')
        ->and($out)->toContain('INFOBIP_2FA_SMS_MESSAGE_ID=MSG-NEW')
        ->and($out)->toContain('INFOBIP_SENDER_ID=uTill');

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/2fa/2/applications')
        && $r['configuration']['allowMultiplePinVerifications'] === false   // a code works once
        && $r['configuration']['pinAttempts'] === 5
        && $r['configuration']['pinTimeToLive'] === '10m'
        && $r['configuration']['sendPinPerPhoneNumberLimit'] === '5/1d'
        && $r['configuration']['sendPinPerApplicationLimit'] === '3000/1d'
        && $r['enabled'] === true);

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/applications/APP-NEW/messages')
        && $r['pinType'] === 'NUMERIC' && $r['pinLength'] === 6 && $r['senderId'] === 'uTill' && $r['language'] === 'en'
        && str_contains($r['messageText'], '{{pin}}') && str_contains($r['messageText'], 'uTill')
        && str_contains($r['messageText'], 'Do not share'));
});

it('warns loudly when there is no registered sender ID, since Nigeria needs one', function () {
    Http::fake([
        'test.api.infobip.com/2fa/2/applications' => Http::response(['applicationId' => 'A'], 201),
        'test.api.infobip.com/2fa/2/applications/A/messages' => Http::response(['messageId' => 'M'], 201),
    ]);

    [, $out] = runSetup();

    expect($out)->toContain('REGISTERED')->and($out)->toContain('silently filtered');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/messages') && ! array_key_exists('senderId', $r->data()));
});

it('shows what it would send on a dry run, and sends nothing', function () {
    Http::fake();

    [$exit, $out] = runSetup(['--dry-run' => true, '--sender' => 'uTill']);

    expect($exit)->toBe(0)->and($out)->toContain('allowMultiplePinVerifications')->and($out)->toContain('{{pin}}');
    Http::assertNothingSent();
});

it('does nothing when already set up, unless forced', function () {
    config(['services.infobip.application_id' => 'APP1', 'services.infobip.sms_message_id' => 'MSG1']);
    Http::fake();

    [$exit, $out] = runSetup();

    expect($exit)->toBe(0)->and($out)->toContain('Already set up');
    Http::assertNothingSent();
});

it('creates only the template when the application already exists', function () {
    config(['services.infobip.application_id' => 'APP-EXISTING']);
    Http::fake(['test.api.infobip.com/2fa/2/applications/APP-EXISTING/messages' => Http::response(['messageId' => 'MSG-2'], 201)]);

    [$exit, $out] = runSetup(['--sender' => 'uTill']);

    expect($exit)->toBe(0)->and($out)->toContain('INFOBIP_2FA_SMS_MESSAGE_ID=MSG-2');
    Http::assertSentCount(1);
});

it('explains a refusal without ever printing the API key', function (int $status, string $hint) {
    Http::fake(['test.api.infobip.com/*' => Http::response(['requestError' => ['serviceException' => ['messageId' => 'UNAUTHORIZED', 'text' => 'Invalid login details']]], $status)]);

    [$exit, $out] = runSetup(['--sender' => 'uTill']);

    expect($exit)->toBe(1)->and($out)->toContain("HTTP {$status}")->and($out)->toContain('Invalid login details')->and($out)->not->toContain('sk_secret_key_123');
    if ($hint) {
        expect($out)->toContain($hint);
    }
})->with([[401, 'INFOBIP_API_KEY'], [403, '2FA scopes'], [500, '']]);

it('tells you how to resume when the application was created but the template failed', function () {
    Http::fake([
        'test.api.infobip.com/2fa/2/applications' => Http::response(['applicationId' => 'APP-HALF'], 201),
        'test.api.infobip.com/2fa/2/applications/APP-HALF/messages' => Http::response(['requestError' => ['serviceException' => ['text' => 'Sender not allowed']]], 400),
    ]);

    [$exit, $out] = runSetup(['--sender' => 'uTill']);

    expect($exit)->toBe(1)->and($out)->toContain('INFOBIP_2FA_APPLICATION_ID=APP-HALF')->and($out)->toContain('Sender not allowed');
});

it('says clearly when Infobip is not configured at all', function () {
    config(['services.infobip.base_url' => null, 'services.infobip.api_key' => null]);
    Http::fake();

    [$exit, $out] = runSetup(['--sender' => 'uTill']);

    expect($exit)->toBe(1)->and($out)->toContain('INFOBIP_BASE_URL');
    Http::assertNothingSent();
});

// ── The whole signup, through the real Infobip gateway (not a test fake) ──

it('runs the full signup through Infobip: send, verify, token, account', function () {
    config(['services.infobip.application_id' => 'APP1', 'services.infobip.sms_message_id' => 'MSG1', 'services.infobip.sender_id' => 'uTill']);
    Http::fake([
        'test.api.infobip.com/2fa/2/pin?*'          => Http::response(['pinId' => 'PIN-E2E', 'to' => '2348031234567', 'smsStatus' => 'MESSAGE_SENT'], 200),
        'test.api.infobip.com/2fa/2/pin/PIN-E2E/verify' => Http::response(['pinId' => 'PIN-E2E', 'verified' => true, 'attemptsRemaining' => 0], 200),
    ]);

    $this->postJson('/api/auth/send-phone-otp', ['phone' => '08031234567'])->assertOk();
    Http::assertSent(fn ($r) => str_contains($r->url(), '/2fa/2/pin') && $r['to'] === '2348031234567' && $r['from'] === 'uTill');

    $token = $this->postJson('/api/auth/verify-phone-otp', ['phone' => '08031234567', 'code' => '482915'])->assertOk()->json('signup_token');
    Http::assertSent(fn ($r) => str_contains($r->url(), '/PIN-E2E/verify') && $r['pin'] === '482915');

    $this->postJson('/api/auth/complete-signup', ['phone' => '08031234567', 'signup_token' => $token, 'password' => '907316'])->assertStatus(201);

    expect(User::first()->phone)->toBe('+2348031234567');
});

it('rejects a wrong code through the real gateway and creates no signup token', function () {
    config(['services.infobip.application_id' => 'APP1', 'services.infobip.sms_message_id' => 'MSG1']);
    Http::fake([
        'test.api.infobip.com/2fa/2/pin?*'              => Http::response(['pinId' => 'PIN-X', 'smsStatus' => 'MESSAGE_SENT'], 200),
        'test.api.infobip.com/2fa/2/pin/PIN-X/verify'   => Http::response(['verified' => false, 'attemptsRemaining' => 4, 'pinError' => 'WRONG_PIN'], 200),
    ]);

    $this->postJson('/api/auth/send-phone-otp', ['phone' => '08031234567'])->assertOk();
    $this->postJson('/api/auth/verify-phone-otp', ['phone' => '08031234567', 'code' => '000000'])->assertStatus(400);

    expect(\Illuminate\Support\Facades\DB::table('phone_verifications')->count())->toBe(0);
});

it('shows customers a calm message, not Infobip details, when sending fails', function () {
    config(['services.infobip.application_id' => 'APP1', 'services.infobip.sms_message_id' => 'MSG1']);
    Http::fake(['test.api.infobip.com/*' => Http::response(['requestError' => ['serviceException' => ['text' => 'Invalid login details for sk_secret_key_123']]], 401)]);

    $r = $this->postJson('/api/auth/send-phone-otp', ['phone' => '08031234567'])->assertStatus(503);

    expect($r->getContent())->not->toContain('Infobip')->not->toContain('sk_secret')->not->toContain('Invalid login');
});
