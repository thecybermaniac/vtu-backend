<?php

return [
    // Comma-separated services to switch off instantly, e.g. VTU_DISABLED_SERVICES=betting,tv
    'disabled_services' => array_values(array_filter(array_map('trim', explode(',', (string) env('VTU_DISABLED_SERVICES', ''))))),

    // Most a single user may spend per calendar day across all purchases (₦500,000).
    'daily_limit_kobo' => (int) env('VTU_DAILY_LIMIT_KOBO', 50_000_000),

    // Allowed amount per purchase, in kobo. Only services where the customer
    // chooses the amount are listed; data and TV packages are priced by the
    // products table. The vendor enforces its own (possibly higher) minimums.
    'amount_limits_kobo' => [
        'airtime'     => ['min' => (int) env('VTU_AIRTIME_MIN_KOBO', 5_000),   'max' => (int) env('VTU_AIRTIME_MAX_KOBO', 5_000_000)],
        'betting'     => ['min' => (int) env('VTU_BETTING_MIN_KOBO', 10_000),  'max' => (int) env('VTU_BETTING_MAX_KOBO', 10_000_000)],
        'electricity' => ['min' => (int) env('VTU_ELECTRICITY_MIN_KOBO', 50_000), 'max' => (int) env('VTU_ELECTRICITY_MAX_KOBO', 10_000_000)],
        'tv'          => ['min' => (int) env('VTU_TV_MIN_KOBO', 50_000),       'max' => (int) env('VTU_TV_MAX_KOBO', 10_000_000)], // renewals only
    ],

    // v1 only: if the vendor has no record of an order, we may resubmit it (safe: same
    // idempotency key) for this long after it was first sent. After that a human decides.
    'resubmit_window_minutes' => (int) env('VTU_RESUBMIT_WINDOW_MINUTES', 30),

    // How long an order can stay unresolved before it is escalated to a human.
    'review_after_minutes' => (int) env('VTU_REVIEW_AFTER_MINUTES', 120),
];
