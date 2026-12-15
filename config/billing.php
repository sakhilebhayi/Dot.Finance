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

    // Access policy when money stops (owner to confirm): a failed renewal keeps access for this many days after the period end, then
    // the subscription is suspended (the platform restricts new paid use; data is never deleted). Paying reactivates it.
    'grace_days' => (int) env('BILLING_GRACE_DAYS', 14),

    // A renewal can reach Finance a little after the period ends; access holds this many days meanwhile.
    'renewal_slack_days' => 3,

    // Event delivery to platforms: give up (status failed, a person looks) after this many tries.
    'event_max_attempts' => 20,

    // Requests per minute per signing key.
    'rate_per_minute' => (int) env('BILLING_API_RATE_PER_MINUTE', 120),
];
