<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\ChangePassword;
use App\Filament\Pages\Dashboard;
use App\Http\Controllers\Admin\CustomerPhotoController;
use App\Http\Controllers\Admin\OrderSlipController;
use App\Http\Controllers\Admin\ShopVerificationPhotoController;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->passwordReset()
            ->profile(ChangePassword::class)
            ->authGuard('admin')
            ->authPasswordBroker('admins')
            ->brandName('Al Basit Traders')
            ->authenticatedRoutes(function (): void {
                Route::get('/customers/{user}/photo/{photo}', CustomerPhotoController::class)
                    ->name('customers.photo');
                Route::get('/shop-verifications/{shopVerification}/photo', ShopVerificationPhotoController::class)
                    ->name('shop-verifications.photo');
                Route::get('/orders/{order}/print', [OrderSlipController::class, 'print'])
                    ->name('orders.slip.print');
                Route::get('/orders/{order}/download', [OrderSlipController::class, 'download'])
                    ->name('orders.slip.download');
            })
            ->colors([
                'primary' => Color::Amber,
            ])
            ->navigationGroups([
                'Catalog',
                'Operations',
                'Delivery Management',
                'Customers',
                'Marketing',
                'System',
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->renderHook(
                PanelsRenderHook::STYLES_AFTER,
                fn (): string => Blade::render('@include(\'filament.hooks.low-stock-styles\')'),
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn (): string => auth('admin')->check()
                    ? Blade::render('@livewire(\'admin-notification-bell\')')
                    : '',
            );
    }
}
