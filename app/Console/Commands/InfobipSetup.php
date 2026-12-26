<?php

namespace App\Console\Commands;

use App\Exceptions\OtpUnavailableException;
use App\Services\InfobipClient;
use Illuminate\Console\Command;

class InfobipSetup extends Command
{
    protected $signature = 'infobip:setup
        {--brand= : Name shown in the SMS (default: APP_NAME)}
        {--sender= : Registered alphanumeric sender ID (default: INFOBIP_SENDER_ID)}
        {--force : Create new ones even if the ids are already configured}
        {--dry-run : Show what would be sent to Infobip, and send nothing}';

    protected $description = 'Create the Infobip 2FA application and SMS message template, and print the ids for .env';

    public function handle(InfobipClient $client): int
    {
        $cfg = config('services.infobip');
        $brand = trim((string) ($this->option('brand') ?: config('app.name')));
        $sender = trim((string) ($this->option('sender') ?: ($cfg['sender_id'] ?? '')));
        $ttl = max(1, (int) $cfg['pin_ttl_minutes']);
        $force = (bool) $this->option('force');
        $dry = (bool) $this->option('dry-run');

        $needApp = $force || empty($cfg['application_id']);
        $needTemplate = $force || empty($cfg['sms_message_id']);

        if (! $needApp && ! $needTemplate) {
            $this->info('Already set up: INFOBIP_2FA_APPLICATION_ID and INFOBIP_2FA_SMS_MESSAGE_ID are configured. Use --force to create new ones.');

            return self::SUCCESS;
        }

        if ($sender === '') {
            $this->warn('No sender ID given. Nigeria requires an alphanumeric sender ID REGISTERED with the networks; without one, messages can be');
            $this->warn('overwritten, blocked, or silently filtered. Ask Infobip to register one, then pass --sender=<ID> (or set INFOBIP_SENDER_ID).');
        }

        $application = [
            'name'          => "{$brand} verification",
            'enabled'       => true,
            'configuration' => [
                'pinAttempts'                   => 5,
                // A code must work once. The default would let a verified code be verified again.
                'allowMultiplePinVerifications' => false,
                'pinTimeToLive'                 => "{$ttl}m",
                'sendPinPerPhoneNumberLimit'    => '5/1d',
                'sendPinPerApplicationLimit'    => ((int) config('security.otp.daily_cap')) . '/1d',
            ],
        ];

        $template = array_filter([
            'language'    => 'en',
            'pinType'     => 'NUMERIC',
            'pinLength'   => 6,
            // The brand is in the text on purpose: Nigerian carriers expect the sender named in the body.
            'messageText' => "{$brand}: your verification code is {{pin}}. Do not share it with anyone.",
            'senderId'    => $sender ?: null,
        ]);

        if ($dry) {
            $this->line('Would create' . ($needApp ? ' this application:' : ' (application already configured):'));
            if ($needApp) {
                $this->line(json_encode($application, JSON_PRETTY_PRINT));
            }
            if ($needTemplate) {
                $this->line('and this SMS message template:');
                $this->line(json_encode($template, JSON_PRETTY_PRINT));
            }

            return self::SUCCESS;
        }

        $applicationId = $needApp ? null : $cfg['application_id'];

        try {
            if ($needApp) {
                $res = $client->post('/2fa/2/applications', $application);
                $applicationId = $res['body']['applicationId'] ?? null;

                if ($res['status'] >= 300 || ! $applicationId) {
                    return $this->failed('creating the application', $res);
                }

                $this->info("Application created: {$applicationId}");
            }

            $messageId = null;
            if ($needTemplate) {
                $res = $client->post("/2fa/2/applications/{$applicationId}/messages", $template);
                $messageId = $res['body']['messageId'] ?? null;

                if ($res['status'] >= 300 || ! $messageId) {
                    $this->line("The application exists ({$applicationId}). Put INFOBIP_2FA_APPLICATION_ID={$applicationId} in .env and run this again to create just the template.");

                    return $this->failed('creating the message template', $res);
                }

                $this->info("SMS message template created: {$messageId}");
            }
        } catch (OtpUnavailableException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('Put these in .env:');
        $this->line("INFOBIP_2FA_APPLICATION_ID={$applicationId}");
        if ($messageId) {
            $this->line("INFOBIP_2FA_SMS_MESSAGE_ID={$messageId}");
        }
        if ($sender !== '') {
            $this->line("INFOBIP_SENDER_ID={$sender}");
        }
        $this->newLine();
        $this->comment('Email codes (changing an email address) need an Infobip Email sending domain and template first; see the README.');

        return self::SUCCESS;
    }

    /** @param array{status:int, body:?array} $res */
    private function failed(string $what, array $res): int
    {
        $text = $res['body']['requestError']['serviceException']['text'] ?? 'no details';

        $this->error("Infobip refused {$what} (HTTP {$res['status']}): {$text}");

        if (in_array($res['status'], [401, 403], true)) {
            $this->line('→ Check INFOBIP_API_KEY and that the key has the 2FA scopes.');
        }

        return self::FAILURE;
    }
}
