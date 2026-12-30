<?php

use App\Http\Controllers\Api\V1\AddressController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\PhoneVerificationController;
use App\Http\Middleware\EnsurePhoneVerified;
use App\Http\Middleware\EnsureShopVerified;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->withoutMiddleware([EnsurePhoneVerified::class, EnsureShopVerified::class])->group(function (): void {
    Route::middleware('throttle:10,1')->group(function (): void {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login', [AuthController::class, 'login']);
        Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
        Route::post('reset-password', [AuthController::class, 'resetPassword']);
    });

    Route::middleware(['auth:sanctum', 'user.active'])->group(function (): void {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::delete('account', [AuthController::class, 'destroyAccount']);
        Route::get('profile', [AuthController::class, 'profile']);
        Route::get('profile/photo/{photo}', [AuthController::class, 'profilePhoto']);
        Route::match(['put', 'patch'], 'profile', [AuthController::class, 'updateProfile']);
        Route::get('phone-verification', [PhoneVerificationController::class, 'show']);
        Route::post('phone-verification', [PhoneVerificationController::class, 'store'])->middleware('throttle:5,1');
        Route::post('phone-verification/firebase', [PhoneVerificationController::class, 'firebase'])
            ->middleware('throttle:5,1,firebase');
    });
});

Route::middleware(['auth:sanctum', 'user.active'])->group(function (): void {
    Route::apiResource('addresses', AddressController::class);
});
