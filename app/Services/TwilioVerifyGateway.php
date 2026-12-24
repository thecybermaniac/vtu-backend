<?php

namespace App\Services;

use App\Contracts\OtpGateway;
use App\Exceptions\OtpUnavailableException;
use Illuminate\Support\Facades\Log;
use Twilio\Exceptions\RestException;
use Twilio\Http\CurlClient;
use Twilio\Rest\Client;

class TwilioVerifyGateway implements OtpGateway
{
    private ?Client $client = null;

    /** Built on first use, so routes that never send a code do not need Twilio credentials at all. */
    private function verify()
    {
        if ($this->client === null) {
            $sid = (string) config('services.twilio.sid');
            $token = (string) config('services.twilio.token');
            $service = (string) config('services.twilio.verify_sid');

            if ($sid === '' || $token === '' || $service === '') {
                throw new OtpUnavailableException('Twilio is not configured (TWILIO_SID, TWILIO_AUTH_TOKEN, TWILIO_VERIFY_SID)');
            }

            $this->client = new Client($sid, $token);
            $this->client->setHttpClient(new CurlClient([CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 10]));
        }

        return $this->client->verify->v2->services((string) config('services.twilio.verify_sid'));
    }

    public function send(string $to, string $channel = 'sms'): void
    {
        try {
            $this->verify()->verifications->create($to, $channel);
        } catch (OtpUnavailableException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error("[otp] could not send a {$channel} code: " . $e->getMessage());

            throw new OtpUnavailableException('Could not send a code', 0, $e);
        }
    }

    public function check(string $to, string $code): bool
    {
        try {
            return $this->verify()->verificationChecks->create(['to' => $to, 'code' => $code])->status === 'approved';
        } catch (OtpUnavailableException $e) {
            throw $e;
        } catch (RestException $e) {
            // 404: no pending code (expired, already used). 429: too many wrong tries for this code.
            if (in_array($e->getStatusCode(), [404, 429], true)) {
                return false;
            }

            Log::error('[otp] check failed: ' . $e->getMessage());

            throw new OtpUnavailableException('Could not check the code', 0, $e);
        } catch (\Throwable $e) {
            Log::error('[otp] check failed: ' . $e->getMessage());

            throw new OtpUnavailableException('Could not check the code', 0, $e);
        }
    }
}
