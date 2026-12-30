<?php

use App\Http\Controllers\Api\V1\SettingController;
use App\Http\Middleware\EnsurePhoneVerified;
use Illuminate\Support\Facades\Route;

Route::get('settings', [SettingController::class, 'index'])
    ->withoutMiddleware(EnsurePhoneVerified::class);
