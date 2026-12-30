<?php

use App\Http\Controllers\Api\V1\ShopVerificationController;
use App\Http\Middleware\EnsureShopVerified;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'user.active'])->withoutMiddleware(EnsureShopVerified::class)->group(function (): void {
    Route::get('shop-verification', [ShopVerificationController::class, 'show']);
    Route::post('shop-verification', [ShopVerificationController::class, 'store'])->middleware('throttle:5,1');
});
