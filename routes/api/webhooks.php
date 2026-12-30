<?php

use App\Http\Controllers\Api\V1\WhatsappWebhookController;
use App\Http\Middleware\EnsurePhoneVerified;
use App\Http\Middleware\EnsureShopVerified;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

// Signature-checked; Meta's delivery bursts must not hit the per-IP API limit.
Route::prefix('webhooks')->withoutMiddleware([ThrottleRequests::class.':api', EnsurePhoneVerified::class, EnsureShopVerified::class])->group(function (): void {
    Route::get('whatsapp', [WhatsappWebhookController::class, 'verify']);
    Route::post('whatsapp', [WhatsappWebhookController::class, 'receive']);
});
