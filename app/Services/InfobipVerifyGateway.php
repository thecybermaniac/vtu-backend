<?php

namespace App\Services;

use App\Contracts\OtpGateway;
use App\Exceptions\OtpUnavailableException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One-time codes through Infobip's 2FA API.
 *
 * Infobip generates the code, sends it, and checks it, so we never see or store a code.
 * Its flow is keyed by a `pinId` returned when a code is sent and needed to check it, so we
 * keep the latest pinId for each recipient in the (shared) cache for as long as the code lives.
 */
class InfobipVerifyGateway implements OtpGateway
{
    /** Verification failures that mean "that code is no good", not "Infobip is broken". */
    private const WRONG_CODE = ['WRONG_PIN', 'PIN_EXPIRED', 'TOO_MANY_ATTEMPTS', 'NO_MORE_PIN_ATTEMPTS', 'PIN_NOT_FOUND', 'NOT_FOUND', 'INVALID_PIN'];

    /** Codes after which the pinId can never succeed, so it is dropped. */
    private const DEAD = ['PIN_EXPIRED', 'TOO_MANY_ATTEMPTS', 'NO_MORE_PIN_ATTEMPTS', 'PIN_NOT_FOUND', 'NOT_FOUND'];

    public function __construct(private InfobipClient $client) {}

    public function send(string $to, string $channel = 'sms'): void
    {
        $cfg = config('services.infobip');

        [$path, $messageId] = match ($channel) {
            'sms'   => ['/2fa/2/pin', $cfg['sms_message_id'] ?? null],
            'email' => ['/2fa/2/pin/email', $cfg['email_message_id'] ?? null],
            default => throw new OtpUnavailableException("Unsupported OTP channel '{$channel}'"),
        };

        if (empty($cfg['application_id']) || empty($messageId)) {
            throw new OtpUnavailableException("Infobip {$channel} codes are not set up (run `php artisan infobip:setup`)");
        }

        $payload = [
            'applicationId' => $cfg['application_id'],
            'messageId'     => $messageId,
            // Infobip wants phone numbers as digits with the country code and no "+".
            'to'            => $channel === 'sms' ? ltrim($to, '+') : $to,
        ];

        if ($channel === 'sms' && ! empty($cfg['sender_id'])) {
            $payload['from'] = $cfg['sender_id'];
        }

        $query = $channel === 'sms' ? ['ncNeeded' => ! empty($cfg['number_lookup']) ? 'true' : 'false'] : [];

        $res = $this->client->post($path, $payload, $query);
        $this->failIfRejected($res, 'send');

        $pinId = $res['body']['pinId'] ?? null;
        $status = (string) ($res['body']['smsStatus'] ?? $res['body']['emailStatus']['name'] ?? '');

        if (! is_string($pinId) || $pinId === '') {
            Log::error('[otp] Infobip accepted the request but returned no pinId');

            throw new OtpUnavailableException('Infobip returned no pinId');
        }

        // The message was refused before it left Infobip (number unreachable, rejected...).
        if (preg_match('/NOT_SENT|UNREACHABLE|REJECTED|INVALID|UNDELIVERABLE/i', $status)) {
            Log::warning("[otp] Infobip did not send the {$channel} code: {$status}");

            throw new OtpUnavailableException("Infobip did not send the code ({$status})");
        }

        // A new code replaces the previous one for this recipient.
        Cache::put($this->cacheKey($to), $pinId, now()->addMinutes(((int) $cfg['pin_ttl_minutes']) + 1));
    }

    public function check(string $to, string $code): bool
    {
        $pinId = Cache::get($this->cacheKey($to));

        // Never sent, or too old to still be valid: nothing to check against.
        if (! is_string($pinId) || $pinId === '') {
            return false;
        }

        $res = $this->client->post('/2fa/2/pin/' . rawurlencode($pinId) . '/verify', ['pin' => $code]);

        // 200: Infobip answers {verified, attemptsRemaining, pinError?}.
        if ($res['status'] >= 200 && $res['status'] < 300) {
            if (($res['body']['verified'] ?? false) === true) {
                Cache::forget($this->cacheKey($to)); // a code works once

                return true;
            }

            if (in_array($res['body']['pinError'] ?? null, self::DEAD, true)) {
                Cache::forget($this->cacheKey($to));
            }

            return false;
        }

        // 4xx with a recognised reason: the code is wrong, expired, or out of attempts. Not an outage.
        $reason = strtoupper((string) ($res['body']['requestError']['serviceException']['messageId'] ?? ''));

        if (in_array($res['status'], [400, 404], true)) {
            if (in_array($reason, self::DEAD, true) || $res['status'] === 404) {
                Cache::forget($this->cacheKey($to));
            }
            if ($reason !== '' && ! in_array($reason, self::WRONG_CODE, true)) {
                Log::warning("[otp] Infobip rejected a verification with an unfamiliar reason: {$reason}");
            }

            return false;
        }

        $this->failIfRejected($res, 'check');

        return false;
    }

    /**
     * Anything that is not a success is an outage to the caller, but each kind is logged for what it
     * is: a bad key or missing scope needs a human, a rate limit needs patience.
     *
     * @param array{status:int, body:?array} $res
     */
    private function failIfRejected(array $res, string $what): void
    {
        $status = $res['status'];

        if ($status >= 200 && $status < 300) {
            return;
        }

        $detail = (string) ($res['body']['requestError']['serviceException']['text'] ?? '');

        if (in_array($status, [401, 403], true)) {
            Log::critical("[otp] Infobip refused the {$what} request (HTTP {$status}): the API key is wrong, revoked, or lacks the 2FA scope. {$detail}");
        } elseif ($status === 429) {
            Log::warning("[otp] Infobip rate-limited the {$what} request");
        } else {
            Log::error("[otp] Infobip {$what} failed (HTTP {$status}) {$detail}");
        }

        throw new OtpUnavailableException("Infobip {$what} failed (HTTP {$status})");
    }

    private function cacheKey(string $to): string
    {
        return 'infobip:pin:' . sha1(strtolower(trim($to)));
    }
}
