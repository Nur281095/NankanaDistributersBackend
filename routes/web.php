<?php

use App\Http\Controllers\JazzCashCheckoutController;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Route;

Route::get('/', function (SettingsService $settings): \Illuminate\View\View {
    return view('welcome', [
        'businessName' => (string) $settings->get('business_name', 'Al Basit Traders'),
        'supportEmail' => (string) $settings->get('support_email', 'albasittradersnankanasahib@gmail.com'),
        'supportPhone' => (string) $settings->get('support_phone', '03084777086'),
    ]);
});

Route::get('/payments/jazzcash/checkout/{token}', [JazzCashCheckoutController::class, 'show'])
    ->where('token', '[A-Za-z0-9]+')
    ->name('payments.jazzcash.checkout');

Route::get('/privacy-policy', function (SettingsService $settings): \Illuminate\View\View {
    return view('legal.privacy-policy', [
        'businessName' => (string) $settings->get('business_name', 'Al Basit Traders'),
        'supportEmail' => (string) $settings->get('support_email', 'support@nankanadistributors.com'),
    ]);
})->name('privacy-policy');

Route::get('/terms-of-service', function (SettingsService $settings): \Illuminate\View\View {
    return view('legal.terms-of-service', [
        'businessName' => (string) $settings->get('business_name', 'Al Basit Traders'),
        'supportEmail' => (string) $settings->get('support_email', 'support@nankanadistributors.com'),
    ]);
})->name('terms-of-service');

Route::get('/account-deletion', function (SettingsService $settings): \Illuminate\View\View {
    return view('legal.account-deletion', [
        'businessName' => (string) $settings->get('business_name', 'Al Basit Traders'),
        'supportEmail' => (string) $settings->get('support_email', 'support@nankanadistributors.com'),
    ]);
})->name('account-deletion');
