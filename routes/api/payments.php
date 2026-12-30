<?php

use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Middleware\EnsurePhoneVerified;
use App\Http\Middleware\EnsureShopVerified;
use Illuminate\Support\Facades\Route;

Route::post('payments/callback/{gateway}', [PaymentController::class, 'callback'])
    ->middleware('throttle:payments-callback')
    ->withoutMiddleware([EnsurePhoneVerified::class, EnsureShopVerified::class]);

Route::middleware(['auth:sanctum', 'user.active'])->group(function (): void {
    Route::post('payments/initiate', [PaymentController::class, 'initiate']);
});
