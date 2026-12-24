<?php

namespace App\Contracts;

use App\Exceptions\OtpUnavailableException;

/** Sends and checks one-time codes. The provider (Twilio Verify) holds the codes; we never see or store them. */
interface OtpGateway
{
    /**
     * @param string $channel sms | email
     *
     * @throws OtpUnavailableException when a code could not be sent
     */
    public function send(string $to, string $channel = 'sms'): void;

    /**
     * True only for a correct, unexpired code. False for a wrong, expired or
     * already-used code.
     *
     * @throws OtpUnavailableException when the provider could not be asked
     */
    public function check(string $to, string $code): bool;
}
