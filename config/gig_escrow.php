<?php

/*
|--------------------------------------------------------------------------
| R-76 Gig escrow (InfoDot <-> Dot.Finance), contract: InfoDot R-76 GIG_ESCROW_CONTRACT.md
|--------------------------------------------------------------------------
| InfoDot's gig board holds a buyer's payment here until the work is accepted. Finance is the only Paystack owner: it takes the
| charge into the platform balance, pays the earner out with a Paystack transfer, or refunds the buyer. Off unless
| GIG_ESCROW_ENABLED=true, and every call is refused (fail closed) while GIG_ESCROW_SECRET_INFODOT is unset.
*/

return [
    'enabled' => (bool) env('GIG_ESCROW_ENABLED', false),

    // Shared secret InfoDot signs its calls with (InfoDot GIG_ESCROW_SECRET), and Finance signs its events to InfoDot with.
    'infodot_secret' => env('GIG_ESCROW_SECRET_INFODOT'),
    'tolerance_seconds' => 300,

    // EA-9 (S-1): when true, only a signature that covers the method and path is accepted (a captured call cannot be replayed against another gig).
    // Leave false until InfoDot signs every gig escrow call that way, then switch it on.
    'require_path_binding' => (bool) env('GIG_ESCROW_REQUIRE_PATH_BINDING', false),
    'max_body_bytes' => 16384,
    'currency' => 'ZAR',

    // Paystack transfer recipient type for South African bank accounts.
    'recipient_type' => env('GIG_ESCROW_RECIPIENT_TYPE', 'basa'),

    // How long the Paystack bank list is cached.
    'banks_cache_seconds' => 86400,

    // Finance -> InfoDot events (durable outbox, delivered inline right after the fact and retried by gig-escrow:flush-outbox).
    'events' => [
        'url' => env('GIG_ESCROW_INFODOT_URL') ?: 'https://infodot.co.za/api/finance/gig-escrow-events',
        'platform' => 'dot-finance',
        'timeout' => (int) env('GIG_ESCROW_EVENT_TIMEOUT', 8),
        'max_attempts' => (int) env('GIG_ESCROW_EVENT_MAX_ATTEMPTS', 15),
    ],
];
