<?php

use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Middleware\EnsurePhoneVerified;
use Illuminate\Support\Facades\Route;

Route::post('payments/callback/{gateway}', [PaymentController::class, 'callback'])
    ->middleware('throttle:payments-callback')
    ->withoutMiddleware(EnsurePhoneVerified::class);

Route::middleware(['auth:sanctum', 'user.active'])->group(function (): void {
    Route::post('payments/initiate', [PaymentController::class, 'initiate']);
});
