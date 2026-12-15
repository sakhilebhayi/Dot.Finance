<?php

use App\Http\Controllers\Billing\BillingDeskController;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\ResolveLedgerContext;
use Illuminate\Support\Facades\Route;

// Central billing 2g: the billing desk for Finance operators. billing.admin is held only in the seller's own ledger
// (BillingOperators); refund decisions also need billing.refund. Registers nothing but routes (route:cache).
Route::middleware(['auth:sanctum', config('jetstream.auth_session'), 'verified', ResolveLedgerContext::class, EnsureCompanyEntitled::class, 'can:billing.admin'])
    ->prefix('billing')->name('billing.')->group(function () {
        Route::get('/', [BillingDeskController::class, 'index'])->name('desk');
        Route::post('/products/{product}/approve', [BillingDeskController::class, 'approveProduct'])->where('product', '[0-9]{1,18}')->name('products.approve');
        Route::post('/prices/{price}/approve', [BillingDeskController::class, 'approvePrice'])->where('price', '[0-9]{1,18}')->name('prices.approve');
        Route::post('/prices/{price}/reject', [BillingDeskController::class, 'rejectPrice'])->where('price', '[0-9]{1,18}')->name('prices.reject');
        Route::post('/refunds/{refund}/approve', [BillingDeskController::class, 'approveRefund'])->where('refund', '[0-9]{1,18}')->middleware('can:billing.refund')->name('refunds.approve');
        Route::post('/refunds/{refund}/reject', [BillingDeskController::class, 'rejectRefund'])->where('refund', '[0-9]{1,18}')->middleware('can:billing.refund')->name('refunds.reject');
    });
