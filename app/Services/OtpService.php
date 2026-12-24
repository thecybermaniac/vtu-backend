<?php

namespace App\Services;

use App\Contracts\OtpGateway;
use App\Exceptions\OtpUnavailableException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Everything that sends a code goes through here, so the daily spending cap cannot be bypassed. */
class OtpService
{
    public function __construct(private OtpGateway $gateway) {}

    /** @throws OtpUnavailableException */
    public function send(string $to, string $channel = 'sms'): void
    {
        $key = 'otp:sent:' . now()->format('Y-m-d');
        Cache::add($key, 0, now()->endOfDay()->addHour());
        $sent = Cache::increment($key);

        if ($sent > (int) config('security.otp.daily_cap')) {
            Log::critical("[otp] DAILY CAP REACHED ({$sent} codes today). Refusing to send. This is either real growth or SMS-pumping fraud: check your Twilio usage and raise OTP_DAILY_CAP only if it is genuine.");

            throw new OtpUnavailableException('Daily OTP cap reached');
        }

        $this->gateway->send($to, $channel);
    }

    /** @throws OtpUnavailableException */
    public function check(string $to, string $code): bool
    {
        return $this->gateway->check($to, $code);
    }
}
