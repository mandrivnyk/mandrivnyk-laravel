<?php

namespace App\Providers\Filament;

use App\Filament\UserMenu\LanguageItems;
use App\Http\Middleware\SetAdminLocale;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Tables\Table;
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
    /** P-77: the one number every admin list starts at, and the options it offers. */
    public const PAGE_OPTIONS = [10, 25, 50, 100];

    public const DEFAULT_PAGE_SIZE = 50;

    /**
     * P-104: the one date format of every admin table. Filament's own is `M j, Y`,
     * American order with Ukrainian month words ("вер 23, 2026"); ours is day first.
     */
    public const DATE_FORMAT = 'j M Y';

    public const DATE_TIME_FORMAT = 'j M Y H:i:s';

    public function boot(): void
    {
        // P-77: every table in the panel, module ones included, is born with these
        // settings; a screen that sets its own overrides them, none needs to.
        Table::configureUsing(fn (Table $table): Table => $table
            ->paginationPageOptions(self::PAGE_OPTIONS)
            ->defaultPaginationPageOption(self::DEFAULT_PAGE_SIZE)
            ->defaultDateDisplayFormat(self::DATE_FORMAT)
            ->defaultDateTimeDisplayFormat(self::DATE_TIME_FORMAT));
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            // P-77: width is the panel's business; no page sets its own.
            ->maxContentWidth(Width::Full)
            // P-268: the sidebar hides entirely on a wide screen, by Filament's own button. The choice
            // lives in the browser (Alpine $persist, localStorage), not in the user row: owner's decision.
            ->sidebarFullyCollapsibleOnDesktop()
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
            // P-516: Suppliers keeps the screen of its profiles' credentials in its own module; listed here, or the panel never looks.
            ->discoverResources(in: app_path('Modules/Suppliers/Filament/Resources'), for: 'App\Modules\Suppliers\Filament\Resources')
            // P-550: Content keeps the screen of the static pages in its own module.
            ->discoverResources(in: app_path('Modules/Content/Filament/Resources'), for: 'App\Modules\Content\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            // Resources are auto-discovered from the module above, but pages
            // are not (P-06): the panel only ever looked at app/Filament/Pages.
            ->discoverPages(in: app_path('Modules/Rental/Filament/Pages'), for: 'App\Modules\Rental\Filament\Pages')
            // P-354: Delivery shows the state of its directory on a screen of its own.
            ->discoverPages(in: app_path('Modules/Delivery/Filament/Pages'), for: 'App\Modules\Delivery\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
            ])
            ->userMenuItems(LanguageItems::all())
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                // P-97 had this first, so that the login page was Ukrainian too. P-672 moves it here,
                // after the session: the language is now the signed-in person's own choice, and
                // `$request->user()` has nothing to resolve through until `StartSession` has run.
                // Everything the panel renders still passes through it, the login page included.
                SetAdminLocale::class,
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
