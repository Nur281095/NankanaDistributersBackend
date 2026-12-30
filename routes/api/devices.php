<?php

use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Middleware\EnsurePhoneVerified;
use App\Http\Middleware\EnsureShopVerified;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'user.active'])->group(function (): void {
    Route::post('devices/token', [DeviceTokenController::class, 'store'])
        // Needed for the verification decision push.
        ->withoutMiddleware(EnsureShopVerified::class);
    Route::delete('devices/token', [DeviceTokenController::class, 'destroy'])
        // Part of logout, which unverified users may always do.
        ->withoutMiddleware([EnsurePhoneVerified::class, EnsureShopVerified::class]);
});
