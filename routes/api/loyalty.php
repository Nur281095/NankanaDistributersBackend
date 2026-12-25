<?php

use App\Http\Controllers\Api\V1\LoyaltyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'user.active'])->group(function (): void {
    Route::get('loyalty', [LoyaltyController::class, 'show']);
    Route::get('loyalty/history', [LoyaltyController::class, 'history']);
    Route::get('loyalty/rewards', [LoyaltyController::class, 'rewards']);
});
