<?php

use App\Http\Controllers\Api\V1\DeliveryCoverageController;
use Illuminate\Support\Facades\Route;

Route::post('delivery-coverage/check', [DeliveryCoverageController::class, 'check'])->middleware('throttle:30,1');
Route::middleware(['auth:sanctum', 'user.active'])->group(function (): void {
    Route::get('addresses/{address}/location', [DeliveryCoverageController::class, 'show']);
    Route::put('addresses/{address}/location', [DeliveryCoverageController::class, 'save']);
    Route::post('addresses/{address}/coverage-requests', [DeliveryCoverageController::class, 'submit']);
    Route::get('delivery-coverage/requests', [DeliveryCoverageController::class, 'index']);
    Route::get('delivery-coverage/requests/{coverageRequest}', [DeliveryCoverageController::class, 'requestDetails']);
});
