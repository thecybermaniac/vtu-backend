<?php

return [
    // Wallet funding limits, in kobo (₦100 – ₦500,000).
    'min_funding_kobo' => (int) env('WALLET_MIN_FUNDING_KOBO', 10_000),
    'max_funding_kobo' => (int) env('WALLET_MAX_FUNDING_KOBO', 50_000_000),

    // The small charge used to verify and tokenize a card. It is credited back
    // to the wallet once the card is saved. Set by the server, never the client.
    'card_link_amount_kobo' => (int) env('WALLET_CARD_LINK_AMOUNT_KOBO', 5_000),
];
