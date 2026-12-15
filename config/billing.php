<?php

/*
|--------------------------------------------------------------------------
| Central billing: Billing API v1 (platforms -> Finance)
|--------------------------------------------------------------------------
| Off by default. While off, a correctly signed call is answered 503 api_disabled; an unsigned or wrongly signed one is always 401.
| Platform keys are made with `php artisan billing:key <platform>`; nothing here holds a secret.
*/

return [
    'api_enabled' => (bool) env('BILLING_API_ENABLED', false),

    // A signed request older or newer than this many seconds is refused.
    'tolerance_seconds' => 300,

    'max_body_bytes' => 65536,

    // South African VAT, in percent. Prices say whether they include it.
    'vat_percent' => 15,

    // Where Paystack sends the buyer after paying, unless the platform gives its own https return_url.
    'return_url' => env('BILLING_RETURN_URL'),

    // Requests per minute per signing key.
    'rate_per_minute' => (int) env('BILLING_API_RATE_PER_MINUTE', 120),
];
