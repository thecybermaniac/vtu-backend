<?php

return [
    // ── OTP (SMS / email codes via Twilio Verify) ─────────────────────────
    // Hard ceiling on codes sent per day across the whole system. SMS-pumping
    // fraud sends thousands of codes to premium numbers; this caps the bill.
    'otp' => [
        'daily_cap' => (int) env('OTP_DAILY_CAP', 3000),
    ],

    // ── Login throttling (failed attempts only) ───────────────────────────
    // The login secret is a 6-digit PIN, so the number of guesses IS the security.
    //   pair:  one phone from one address     5 failures → 15 minutes
    //   phone: one phone from anywhere       10 failures → 1 hour   (stops distributed guessing)
    //   ip:    one address, any phone        30 failures → 1 hour   (stops password spraying)
    'login' => [
        'pair_max'   => 5,  'pair_decay'  => 900,
        'phone_max'  => 10, 'phone_decay' => 3600,
        'ip_max'     => 30, 'ip_decay'    => 3600,
    ],

    // How long a phone number stays "verified" while the person finishes signing up.
    'signup_token_minutes' => 15,

    // How long a login stays valid. A lost or stolen phone cannot be signed in forever.
    'token_days' => (int) env('AUTH_TOKEN_DAYS', 30),
];
