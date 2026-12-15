<?php

/*
|--------------------------------------------------------------------------
| R-53 Paystack (licence billing)
|--------------------------------------------------------------------------
| Paystack is the card processor behind InfoDot's paid user licences. No key means the whole feature is off: the checkout
| answers 503 and the webhook refuses everything. The key lives in the environment only; it is never committed or logged.
| A live key starts no new payment unless InfoDot says it is live (App\Services\Paystack\CommercialGate).
*/

return [
    'secret_key' => env('PAYSTACK_SECRET_KEY'),
    'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
    'timeout' => (int) env('PAYSTACK_TIMEOUT', 15),

    // InfoDot commercial readiness (C1, C2). A test key (sk_test_) may start payments at any time; a live key (sk_live_) only while
    // InfoDot's commercial mode is live, which Finance reads here (https://<infodot>/api/commercial/mode). Unset = a live key starts nothing.
    // Central billing 2a: how long an event about something Finance does not know yet waits for it before a person must look.
    'webhooks' => [
        'wait_days' => (int) env('PAYSTACK_WEBHOOK_WAIT_DAYS', 7),
    ],

    'commercial' => [
        'mode_url' => env('COMMERCIAL_MODE_URL'),
        'cache_seconds' => 30,
    ],
];
