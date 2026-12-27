<?php

namespace Tests\Support;

use App\Contracts\OtpGateway;
use App\Exceptions\OtpUnavailableException;

/** A code provider the test controls. Like the real one, a code only works for a number it was sent to. */
class FakeOtpGateway implements OtpGateway
{
    /** @var array<int,array{0:string,1:string}> */
    public array $sent = [];

    /** @var array<int,array{0:string,1:string}> */
    public array $checks = [];

    public bool $failSend = false;
    public bool $failCheck = false;
    public string $validCode = '123456';

    public function send(string $to, string $channel = 'sms'): void
    {
        if ($this->failSend) {
            throw new OtpUnavailableException('provider down: secret internal detail SK123');
        }

        $this->sent[] = [$to, $channel];
    }

    public function check(string $to, string $code): bool
    {
        $this->checks[] = [$to, $code];

        if ($this->failCheck) {
            throw new OtpUnavailableException('provider down: secret internal detail SK123');
        }

        return $code === $this->validCode && collect($this->sent)->contains(fn ($s) => $s[0] === $to);
    }

    public function sentTo(string $to): int
    {
        return collect($this->sent)->filter(fn ($s) => $s[0] === $to)->count();
    }
}
