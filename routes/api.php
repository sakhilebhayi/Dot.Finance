<?php

use App\Http\Controllers\Api\ConnectEquipmentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Equipment that arrived on an order, read by Dot.Assets in the person's own name (docs/STOCK.md). 404 unless switched on.
Route::get('/connect/v1/equipment/{uuid}', ConnectEquipmentController::class)->whereUuid('uuid')
    ->middleware(['throttle:dotconnect', 'dotconnect.pass:records.read,person'])->name('api.connect.equipment');

// --- intel ---
require __DIR__.'/intel_api.php';
// --- end intel ---
