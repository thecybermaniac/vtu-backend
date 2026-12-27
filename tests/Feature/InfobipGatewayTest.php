<?php

use App\Exceptions\OtpUnavailableException;
use App\Services\InfobipVerifyGateway;
use App\Services\TwilioVerifyGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const IB = 'https://test.api.infobip.com';

beforeEach(function () {
    config(['services.otp.driver' => 'infobip', 'services.infobip' => [
        'base_url' => 'test.api.infobip.com', 'api_key' => 'sk_secret_key_123', 'application_id' => 'APP1',
        'sms_message_id' => 'SMSMSG1', 'email_message_id' => 'MAILMSG1', 'sender_id' => 'uTill',
        'pin_ttl_minutes' => 10, 'number_lookup' => false,
    ]]);
    Cache::flush();
    $this->gateway = app(InfobipVerifyGateway::class);
});

function pinKey(string $to): string
{
    return 'infobip:pin:' . sha1(strtolower(trim($to)));
}

function sentOk(string $pinId = 'PIN123', array $extra = []): array
{
    return array_merge(['pinId' => $pinId, 'to' => '2348031234567', 'ncStatus' => 'NC_NOT_CONFIGURED', 'smsStatus' => 'MESSAGE_SENT'], $extra);
}

// ── Sending ───────────────────────────────────────────────────────────────

it('sends an SMS code the way Infobip documents it, and keeps the pinId', function () {
    Http::fake([IB . '/*' => Http::response(sentOk(), 200)]);

    $this->gateway->send('+2348031234567', 'sms');

    Http::assertSent(fn ($r) => $r->method() === 'POST'
        && $r->url() === IB . '/2fa/2/pin?ncNeeded=false'
        && $r->header('Authorization')[0] === 'App sk_secret_key_123'
        && $r['applicationId'] === 'APP1' && $r['messageId'] === 'SMSMSG1'
        && $r['to'] === '2348031234567'      // digits only, no "+"
        && $r['from'] === 'uTill');
    expect(Cache::get(pinKey('+2348031234567')))->toBe('PIN123');
});

it('turns number lookup on when asked', function () {
    config(['services.infobip.number_lookup' => true]);
    Http::fake([IB . '/*' => Http::response(sentOk(), 200)]);

    $this->gateway->send('+2348031234567');

    Http::assertSent(fn ($r) => str_contains($r->url(), 'ncNeeded=true'));
});

it('omits the sender when none is configured instead of sending an empty one', function () {
    config(['services.infobip.sender_id' => null]);
    Http::fake([IB . '/*' => Http::response(sentOk(), 200)]);

    $this->gateway->send('+2348031234567');

    Http::assertSent(fn ($r) => ! array_key_exists('from', $r->data()));
});

it('sends an email code through the email endpoint', function () {
    Http::fake([IB . '/*' => Http::response(['pinId' => 'EPIN1', 'to' => 'a@example.com', 'emailStatus' => ['name' => 'PENDING_ACCEPTED']], 200)]);

    $this->gateway->send('a@example.com', 'email');

    Http::assertSent(fn ($r) => $r->url() === IB . '/2fa/2/pin/email' && $r['messageId'] === 'MAILMSG1' && $r['to'] === 'a@example.com' && ! array_key_exists('from', $r->data()));
    expect(Cache::get(pinKey('a@example.com')))->toBe('EPIN1');
});

it('replaces the previous code when another is sent, so only the newest pinId is checked', function () {
    Http::fake([IB . '/*' => Http::sequence()->push(sentOk('OLD'), 200)->push(sentOk('NEW'), 200)]);

    $this->gateway->send('+2348031234567');
    $this->gateway->send('+2348031234567');

    expect(Cache::get(pinKey('+2348031234567')))->toBe('NEW');
});

it('keeps different recipients apart', function () {
    Http::fake([IB . '/*' => Http::sequence()->push(sentOk('A'), 200)->push(sentOk('B'), 200)]);

    $this->gateway->send('+2348031234567');
    $this->gateway->send('+2348099999999');

    expect(Cache::get(pinKey('+2348031234567')))->toBe('A')->and(Cache::get(pinKey('+2348099999999')))->toBe('B');
});

it('refuses to send when Infobip is not configured, without making a request', function (string $key) {
    config(["services.infobip.{$key}" => null]);
    Http::fake();

    expect(fn () => $this->gateway->send('+2348031234567'))->toThrow(OtpUnavailableException::class);
    Http::assertNothingSent();
})->with(['base_url', 'api_key', 'application_id', 'sms_message_id']);

it('says email codes are not set up when there is no email template, and unsupported channels are refused', function () {
    config(['services.infobip.email_message_id' => null]);
    Http::fake();

    expect(fn () => $this->gateway->send('a@example.com', 'email'))->toThrow(OtpUnavailableException::class, 'not set up')
        ->and(fn () => $this->gateway->send('+2348031234567', 'carrier-pigeon'))->toThrow(OtpUnavailableException::class);
    Http::assertNothingSent();
});

it('treats every failure to send as an outage, and a bad key as an alert', function (int $status, string $level) {
    Http::fake([IB . '/*' => Http::response(['requestError' => ['serviceException' => ['messageId' => 'X', 'text' => 'nope']]], $status)]);
    Log::spy();

    expect(fn () => $this->gateway->send('+2348031234567'))->toThrow(OtpUnavailableException::class);
    Log::shouldHaveReceived($level)->once();
    expect(Cache::get(pinKey('+2348031234567')))->toBeNull();
})->with([
    'bad key'      => [401, 'critical'],
    'no scope'     => [403, 'critical'],
    'rate limited' => [429, 'warning'],
    'server error' => [500, 'error'],
    'bad request'  => [400, 'error'],
]);

it('treats a message Infobip refused to send as a failure, not a success', function (string $status) {
    Http::fake([IB . '/*' => Http::response(sentOk('PINX', ['smsStatus' => $status]), 200)]);

    expect(fn () => $this->gateway->send('+2348031234567'))->toThrow(OtpUnavailableException::class);
    expect(Cache::get(pinKey('+2348031234567')))->toBeNull();
})->with(['MESSAGE_NOT_SENT', 'NC_DESTINATION_UNREACHABLE', 'REJECTED_NETWORK']);

it('fails when Infobip returns no pinId, rather than pretending a code is on its way', function () {
    Http::fake([IB . '/*' => Http::response(['smsStatus' => 'MESSAGE_SENT'], 200)]);

    expect(fn () => $this->gateway->send('+2348031234567'))->toThrow(OtpUnavailableException::class);
});

it('treats a network failure as an outage', function () {
    Http::fake([IB . '/*' => fn () => throw new ConnectionException('cURL error 28: timed out')]);

    expect(fn () => $this->gateway->send('+2348031234567'))->toThrow(OtpUnavailableException::class);
});

it('never puts the API key in an error, a log line, or a thrown message', function () {
    Http::fake([IB . '/*' => Http::response('boom', 500)]);
    Log::spy();

    try {
        $this->gateway->send('+2348031234567');
    } catch (OtpUnavailableException $e) {
        expect($e->getMessage())->not->toContain('sk_secret_key_123');
    }

    Log::shouldNotHaveReceived('error', fn ($message) => str_contains((string) $message, 'sk_secret_key_123'));
});

// ── Checking ──────────────────────────────────────────────────────────────

function afterSend(string $to = '+2348031234567', string $pinId = 'PIN123'): void
{
    Cache::put(pinKey($to), $pinId, now()->addMinutes(10));
}

it('accepts the right code once, then forgets it', function () {
    afterSend();
    Http::fake([IB . '/*' => Http::response(['pinId' => 'PIN123', 'msisdn' => '2348031234567', 'verified' => true, 'attemptsRemaining' => 0], 200)]);

    expect($this->gateway->check('+2348031234567', '482915'))->toBeTrue();
    Http::assertSent(fn ($r) => $r->url() === IB . '/2fa/2/pin/PIN123/verify' && $r['pin'] === '482915');

    // The second use of the same code never even reaches Infobip.
    Http::fake();
    expect($this->gateway->check('+2348031234567', '482915'))->toBeFalse();
    Http::assertNothingSent();
});

it('rejects a wrong code but keeps the pinId so the person can retry', function () {
    afterSend();
    Http::fake([IB . '/*' => Http::response(['pinId' => 'PIN123', 'verified' => false, 'attemptsRemaining' => 3, 'pinError' => 'WRONG_PIN'], 200)]);

    expect($this->gateway->check('+2348031234567', '000000'))->toBeFalse()
        ->and(Cache::get(pinKey('+2348031234567')))->toBe('PIN123');
});

it('forgets a code that can never succeed: expired, or out of attempts', function (string $reason) {
    afterSend();
    Http::fake([IB . '/*' => Http::response(['pinId' => 'PIN123', 'verified' => false, 'attemptsRemaining' => 0, 'pinError' => $reason], 200)]);

    expect($this->gateway->check('+2348031234567', '000000'))->toBeFalse()
        ->and(Cache::get(pinKey('+2348031234567')))->toBeNull();
})->with(['PIN_EXPIRED', 'NO_MORE_PIN_ATTEMPTS', 'TOO_MANY_ATTEMPTS']);

it('reads Infobip\'s error-style rejections as a wrong code, not an outage', function (int $status, string $reason, bool $forgotten) {
    afterSend();
    Http::fake([IB . '/*' => Http::response(['requestError' => ['serviceException' => ['messageId' => $reason, 'text' => 'x']]], $status)]);

    expect($this->gateway->check('+2348031234567', '000000'))->toBeFalse()
        ->and(Cache::get(pinKey('+2348031234567')) === null)->toBe($forgotten);
})->with([
    'wrong pin'      => [400, 'WRONG_PIN', false],
    'expired'        => [400, 'PIN_EXPIRED', true],
    'too many tries' => [400, 'TOO_MANY_ATTEMPTS', true],
    'pin not found'  => [404, 'NOT_FOUND', true],
    'unknown 400'    => [400, 'SOMETHING_NEW', false],
]);

it('says false, and does not call Infobip, when no code was ever sent to that recipient', function () {
    Http::fake();

    expect($this->gateway->check('+2348031234567', '482915'))->toBeFalse();
    Http::assertNothingSent();
});

it('does not let a code sent to one number verify another', function () {
    afterSend('+2348031234567');
    Http::fake();

    expect($this->gateway->check('+2348099999999', '482915'))->toBeFalse();
    Http::assertNothingSent();
});

it('treats a bad key or an outage while checking as an outage, never as a wrong code', function (int $status) {
    afterSend();
    Http::fake([IB . '/*' => Http::response('', $status)]);

    expect(fn () => $this->gateway->check('+2348031234567', '482915'))->toThrow(OtpUnavailableException::class);
    // The code was not consumed by an outage: the person can try again.
    expect(Cache::get(pinKey('+2348031234567')))->toBe('PIN123');
})->with([401, 403, 429, 500, 503]);

it('treats a timeout while checking as an outage', function () {
    afterSend();
    Http::fake([IB . '/*' => fn () => throw new ConnectionException('timed out')]);

    expect(fn () => $this->gateway->check('+2348031234567', '482915'))->toThrow(OtpUnavailableException::class);
});

// ── Which provider is used ────────────────────────────────────────────────

it('uses Infobip by default and can still be pointed at Twilio', function () {
    expect(app(\App\Contracts\OtpGateway::class))->toBeInstanceOf(InfobipVerifyGateway::class);

    config(['services.otp.driver' => 'twilio']);
    app()->forgetInstance(\App\Contracts\OtpGateway::class);

    expect(app(\App\Contracts\OtpGateway::class))->toBeInstanceOf(TwilioVerifyGateway::class);
});

it('tolerates the base URL written with or without a scheme or trailing slash', function (string $given) {
    config(['services.infobip.base_url' => $given]);
    Http::fake([IB . '/*' => Http::response(sentOk(), 200)]);

    $this->gateway->send('+2348031234567');

    Http::assertSent(fn ($r) => str_starts_with($r->url(), IB . '/2fa/2/pin'));
})->with(['test.api.infobip.com', 'https://test.api.infobip.com', 'https://test.api.infobip.com/', ' test.api.infobip.com ']);
