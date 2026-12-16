<?php

use App\Http\Controllers\Api\Billing\AccountController;
use App\Http\Controllers\Api\Billing\CheckoutController;
use App\Http\Controllers\Api\Billing\EntitlementController;
use App\Http\Controllers\Api\Billing\PlatformController;
use App\Http\Controllers\Api\Billing\PriceController;
use App\Http\Controllers\Api\Billing\ProductController;
use App\Http\Controllers\Api\Billing\QuoteController;
use App\Http\Controllers\Api\Billing\RefundController;
use App\Http\Controllers\Api\Billing\SubscriptionController;
use App\Http\Controllers\Api\EcosystemMembershipController;
use App\Http\Controllers\Api\EmallSalesController;
use App\Http\Controllers\Api\GigEscrowController;
use App\Http\Controllers\Api\LicenceCancelController;
use App\Http\Controllers\Api\LicenceCheckoutController;
use App\Http\Controllers\Api\LicenceEntitlementController;
use App\Http\Controllers\Api\LicencePaymentsController;
use App\Http\Controllers\Api\PaystackWebhookController;
use App\Http\Middleware\BillingIdempotency;
use App\Http\Middleware\VerifyBillingPlatformCall;
use App\Http\Middleware\VerifyGigEscrowCall;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Signed server-to-server endpoints (prefix /api). No session, no user, no CSRF: each call proves itself with
| an HMAC signature over the timestamp and the raw body, and a refusal is always the same generic 401.
|--------------------------------------------------------------------------
| Required from routes/api.php. Registers routes only (route:cache).
*/

// InfoDot -> this app: a company's membership changed (the same endpoint Dot.Files and Dot.docs expose).
Route::post('/ecosystem/membership', EcosystemMembershipController::class)->middleware('throttle:60,1')->name('api.ecosystem.membership');

// Dot.Emall -> this app: a delivery of seller sale lines (contract: docs/integrations/emall-sales-contract.md).
Route::post('/integrations/emall/sales', EmallSalesController::class)->middleware('throttle:60,1')->name('api.integrations.emall.sales');

// InfoDot -> this app: start a licence batch checkout (R-53, signed; contract r53/CONTRACT.md).
Route::post('/licences/checkout', LicenceCheckoutController::class)->middleware('throttle:60,1')->name('api.licences.checkout');
Route::post('/licences/cancel', LicenceCancelController::class)->middleware('throttle:60,1')->name('api.licences.cancel');

// Paystack -> this app: licence billing events (R-53). Verified by x-paystack-signature (HMAC-SHA512 of the raw body); not a signed Dot call.
Route::post('/paystack/webhook', PaystackWebhookController::class)->middleware('throttle:240,1')->name('api.paystack.webhook');

// InfoDot -> this app: read what Finance holds for a company (R-53, signed GET; reconciliation only).
Route::get('/entitlements/{teamUuid}', LicenceEntitlementController::class)->whereUuid('teamUuid')->middleware('throttle:120,1')->name('api.licences.entitlements');

// InfoDot -> this app: a company's licence payments and their invoices, for its billing page (commercial readiness C4, signed GET, read-only).
Route::get('/licences/payments/{teamUuid}', LicencePaymentsController::class)->whereUuid('teamUuid')->middleware('throttle:120,1')->name('api.licences.payments');

// InfoDot -> this app: gig escrow, held gig payments (R-76, signed with GIG_ESCROW_SECRET_INFODOT; off unless GIG_ESCROW_ENABLED).
Route::prefix('gig-escrow')->middleware([VerifyGigEscrowCall::class, 'throttle:120,1'])->group(function () {
    Route::get('/banks', [GigEscrowController::class, 'banks'])->name('api.gig-escrow.banks');
    Route::post('/recipients', [GigEscrowController::class, 'recipients'])->name('api.gig-escrow.recipients');
    Route::post('/charges', [GigEscrowController::class, 'charge'])->name('api.gig-escrow.charges');
    Route::post('/charges/{gigRef}/release', [GigEscrowController::class, 'release'])->whereUuid('gigRef')->name('api.gig-escrow.release');
    Route::post('/charges/{gigRef}/refund', [GigEscrowController::class, 'refund'])->whereUuid('gigRef')->name('api.gig-escrow.refund');
    Route::post('/payouts', [GigEscrowController::class, 'payout'])->name('api.gig-escrow.payouts');
    Route::post('/charges/{gigRef}/cancel', [GigEscrowController::class, 'cancel'])->whereUuid('gigRef')->name('api.gig-escrow.cancel');
});

// Central billing: Billing API v1 (platforms -> Finance). Each platform signs with its own key (billing_platform_credentials); every
// write carries an Idempotency-Key. Off until BILLING_API_ENABLED. Design: central billing ARCHITECTURE_AND_API section 4.
Route::prefix('billing/v1')->middleware([VerifyBillingPlatformCall::class, 'throttle:billing-api', BillingIdempotency::class])->name('api.billing.')->group(function () {
    Route::get('/platform', PlatformController::class)->name('platform');
    Route::put('/products/{code}', ProductController::class)->where('code', '[a-z0-9][a-z0-9_.-]{1,79}')->name('products.put');
    Route::get('/prices', PriceController::class)->name('prices');
    Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
    Route::get('/accounts/{id}', [AccountController::class, 'show'])->whereUuid('id')->name('accounts.show');
    Route::post('/quotes', QuoteController::class)->name('quotes');
    Route::post('/checkouts', CheckoutController::class)->name('checkouts');
    Route::get('/accounts/{id}/subscriptions', [SubscriptionController::class, 'index'])->whereUuid('id')->name('subscriptions.index');
    Route::get('/accounts/{id}/invoices', [SubscriptionController::class, 'invoices'])->whereUuid('id')->name('invoices.index');
    Route::get('/accounts/{id}/entitlements', [EntitlementController::class, 'show'])->whereUuid('id')->name('entitlements');
    Route::get('/payments/{reference}', [EntitlementController::class, 'payment'])->where('reference', '[A-Za-z0-9_.-]{1,120}')->name('payments.show');
    Route::post('/refund-requests', [RefundController::class, 'store'])->name('refunds.store');
    Route::post('/subscriptions/{id}/cancel', [SubscriptionController::class, 'cancel'])->whereUuid('id')->name('subscriptions.cancel');
});
