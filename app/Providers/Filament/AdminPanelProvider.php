<?php

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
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
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            // Each module owns its admin screens (ADR 0004): resources live beside the
            // rest of the module rather than piling up in one app-wide folder.
            ->discoverResources(in: app_path('Modules/Rental/Filament/Resources'), for: 'App\Modules\Rental\Filament\Resources')
            // P-60: Orders keeps its admin screens in its own module, so the panel has to
            // be told where to look - discovery only ever searches the folders listed here.
            ->discoverResources(in: app_path('Modules/Orders/Filament/Resources'), for: 'App\Modules\Orders\Filament\Resources')
            // P-61: Customers likewise; the client screens live in their own module.
            ->discoverResources(in: app_path('Modules/Customers/Filament/Resources'), for: 'App\Modules\Customers\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            // Resources are auto-discovered from the module above, but pages
            // are not (P-06): the panel only ever looked at app/Filament/Pages.
            ->discoverPages(in: app_path('Modules/Rental/Filament/Pages'), for: 'App\Modules\Rental\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
