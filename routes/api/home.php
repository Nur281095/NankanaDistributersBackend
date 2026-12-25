<?php

use App\Http\Controllers\Api\V1\HomeController;
use Illuminate\Support\Facades\Route;

Route::get('home', HomeController::class);
Route::patch('home/sections/{section}/order', [HomeController::class, 'updateOrder'])
    ->whereNumber('section')
    ->middleware(['auth:sanctum', 'user.active']);
