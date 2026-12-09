<?php

use Dot\Connect\Http\Controllers\EventsController;
use Dot\Connect\Http\Controllers\StandardController;
use Dot\Connect\Http\Controllers\WorkController;
use Illuminate\Support\Facades\Route;

/*
 * Dot Connect, platform side. Server to server only: no session, no cookie, no CSRF token, every request carries a
 * pass InfoDot issued. With DOTCONNECT_ENABLED false every route here answers 404.
 */
Route::prefix('api/connect/v1')->middleware('throttle:dotconnect')->group(function () {
    Route::post('events', EventsController::class)->middleware('dotconnect.pass:events.deliver')->name('dotconnect.events');

    Route::get('health', [StandardController::class, 'health'])->middleware('dotconnect.pass')->name('dotconnect.health');
    Route::get('summary', [StandardController::class, 'summary'])->middleware('dotconnect.pass:summary.read')->name('dotconnect.summary');
    Route::get('records', [StandardController::class, 'records'])->middleware('dotconnect.pass:records.read,person')->name('dotconnect.records');
    Route::get('open', [StandardController::class, 'open'])->middleware('dotconnect.pass:person')->name('dotconnect.open');

    // Contract 0.4: work from InfoDot (a process step becomes a record here) and where that work stands.
    Route::post('work', [WorkController::class, 'create'])->middleware('dotconnect.pass:work.create,person')->name('dotconnect.work');
    Route::post('work/status', [WorkController::class, 'status'])->middleware('dotconnect.pass:work.read')->name('dotconnect.work.status');
});
