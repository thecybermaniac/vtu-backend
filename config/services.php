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
