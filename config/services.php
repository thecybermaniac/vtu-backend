<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    // Which provider sends one-time codes: "infobip" (default) or "twilio".
    'otp' => [
        'driver' => env('OTP_DRIVER', 'infobip'),
    ],

    // Infobip 2FA API. Create the application and message template once with
    // `php artisan infobip:setup`, then put the ids it prints in .env.
    'infobip' => [
        // Account-specific, shown on the Infobip portal home page, e.g. https://xxxxx.api.infobip.com
        'base_url'         => env('INFOBIP_BASE_URL'),
        'api_key'          => env('INFOBIP_API_KEY'),
        'application_id'   => env('INFOBIP_2FA_APPLICATION_ID'),
        'sms_message_id'   => env('INFOBIP_2FA_SMS_MESSAGE_ID'),
        // Optional: only needed for email codes (changing an email address).
        'email_message_id' => env('INFOBIP_2FA_EMAIL_MESSAGE_ID'),
        // Must be an alphanumeric sender ID REGISTERED for Nigeria (see README).
        'sender_id'        => env('INFOBIP_SENDER_ID'),
        // How long a code stays valid. Keep equal to the application's pinTimeToLive.
        'pin_ttl_minutes'  => (int) env('INFOBIP_PIN_TTL_MINUTES', 10),
        // Infobip checks a number is reachable before sending (default on their side). Set true to
        // keep that; it avoids paying to text dead numbers but may be billed separately: ask Infobip.
        'number_lookup'    => (bool) env('INFOBIP_NUMBER_LOOKUP', false),
    ],

    'twilio' => [
        'sid'        => env('TWILIO_SID'),
        'token'      => env('TWILIO_AUTH_TOKEN'),
        'verify_sid' => env('TWILIO_VERIFY_SID'),
    ],
    'paystack' => [
        'secret'       => env('PAYSTACK_SECRET_KEY'),
        'callback_url' => env('PAYSTACK_CALLBACK_URL', 'vtuapp://paystack/callback'),
    ],
    'vtu' => [
        // Which vtu.ng API the purchase engine talks to: "v1" (api.vtu.ng, API key)
        // or "v2" (the older wp-json JWT API, kept for a quick rollback).
        'driver'         => env('VTU_DRIVER', 'v1'),

        // v1: API key. Use the SANDBOX host + a vtu_sk_test_ key until you have tested.
        'api_key'        => env('VTU_API_KEY'),
        'base_url'       => env('VTU_BASE_URL', 'https://api.vtu.ng/v1'),
        'webhook_secret' => env('VTU_WEBHOOK_SECRET'),

        // v2 (legacy)
        'username' => env('VTU_USERNAME'),
        'password' => env('VTU_PASSWORD'),
    ],
    'supabase' => [
        'url'    => env('SUPABASE_URL'),
        'key'    => env('SUPABASE_SERVICE_ROLE_KEY'),
        'bucket' => env('SUPABASE_BUCKET', 'uTill_storage'),
    ],

];
