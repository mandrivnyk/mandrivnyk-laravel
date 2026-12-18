<?php

namespace App\Providers;

use App\Console\Commands\DevLoginLinkCommand;
use App\Modules\Content\Console\Commands\ContentBlogImportCommand;
use App\Modules\Content\Console\Commands\ContentBlogVerifyCommand;
use App\Modules\Content\Console\Commands\ContentPagesImportCommand;
use App\Modules\Content\Console\Commands\ContentPagesVerifyCommand;
use App\Modules\Content\Etl\LegacyBlogRepository;
use App\Modules\Content\Etl\LegacyBlogSource;
use App\Modules\Content\Etl\LegacyPageRepository;
use App\Modules\Content\Etl\LegacyPageSource;
use App\Modules\Customers\Console\Commands\ClaimsReachCommand;
use App\Modules\Customers\Console\Commands\ClientsImportCommand;
use App\Modules\Customers\Console\Commands\ClientsPhoneGroupsCommand;
use App\Modules\Customers\Console\Commands\ClientsVerifyCommand;
use App\Modules\Customers\Console\Commands\MailCheckCommand;
use App\Modules\Customers\Etl\LegacyContactRepository;
use App\Modules\Customers\Etl\LegacyContactSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Policies\ClientPolicy;
use App\Modules\Delivery\Console\Commands\NovaPoshtaLoadCommand;
use App\Modules\Legacy\Console\Commands\LegacyDbOriginCommand;
use App\Modules\Orders\Console\Commands\OrdersImportCommand;
use App\Modules\Orders\Console\Commands\OrdersPruneVanishedCommand;
use App\Modules\Orders\Console\Commands\OrdersVerifyCommand;
use App\Modules\Orders\Etl\LegacyOrderRepository;
use App\Modules\Orders\Etl\LegacyOrderSource;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderStatusLabel;
use App\Modules\Orders\Policies\OrderPolicy;
use App\Modules\Orders\Policies\OrderStatusLabelPolicy;
use App\Modules\Rental\Console\Commands\RentalCatalogueCategoryFieldsImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueCategoryFieldsVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueCategoryImagesImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueCategoryImagesVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueCollectionsImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueCollectionsVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueFeaturesImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueFeaturesVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueIconsAssignCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueImagesImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueImagesMarkRemovedCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueImagesPruneOrphansCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueImagesVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueLanguageGuardCommand;
use App\Modules\Rental\Console\Commands\RentalCataloguePruneNonRentalCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueRepairCategorySeedCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueShortNamesFillCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueSlugsVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueTagsImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueTagsVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueVariantsImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueVariantsVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueVerifyAllCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalDemoStatesCommand;
use App\Modules\Rental\Console\Commands\RentalFleetApplySheetCommand;
use App\Modules\Rental\Console\Commands\RentalFleetReadSheetBookingsCommand;
use App\Modules\Rental\Console\Commands\RentalFleetReadSheetCommand;
use App\Modules\Rental\Etl\LegacyCatalogueRepository;
use App\Modules\Rental\Etl\LegacyCatalogueSource;
use App\Modules\Rental\Etl\LegacyCategoryFieldsRepository;
use App\Modules\Rental\Etl\LegacyCategoryFieldsSource;
use App\Modules\Rental\Etl\LegacyCategoryImageFiles;
use App\Modules\Rental\Etl\LegacyCategoryImageRepository;
use App\Modules\Rental\Etl\LegacyCategoryImageSource;
use App\Modules\Rental\Etl\LegacyCollectionRepository;
use App\Modules\Rental\Etl\LegacyCollectionSource;
use App\Modules\Rental\Etl\LegacyFeatureRepository;
use App\Modules\Rental\Etl\LegacyFeatureSource;
use App\Modules\Rental\Etl\LegacyImageDerivativeLocator;
use App\Modules\Rental\Etl\LegacyImageFileLocator;
use App\Modules\Rental\Etl\LegacyImageRepository;
use App\Modules\Rental\Etl\LegacyImageSource;
use App\Modules\Rental\Etl\LegacyTagRepository;
use App\Modules\Rental\Etl\LegacyTagSource;
use App\Modules\Rental\Etl\LegacyVariantRepository;
use App\Modules\Rental\Etl\LegacyVariantSource;
use App\Modules\Rental\Fleet\BoardMarks;
use App\Modules\Rental\Fleet\HistoricalPeak;
use App\Modules\Rental\Models\CurrentShopSetting;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Policies\DepositPolicy;
use App\Modules\Rental\Policies\FleetUnitPolicy;
use App\Modules\Rental\Policies\RentalBookingPolicy;
use App\Modules\Rental\ShopTime;
use App\Modules\Seo\Console\Commands\SeoBaselineCommand;
use App\Modules\Seo\Console\Commands\SeoBaselineCompareCommand;
use App\Modules\Sites\Console\Commands\SitesHiddenProductsCollectCommand;
use App\Modules\Sites\Console\Commands\SitesHiddenProductsVerifyCommand;
use App\Modules\Sites\Console\Commands\SitesSitemapVerifyCommand;
use App\Modules\Sites\Console\Commands\SitesSnapshotContentCommand;
use App\Modules\Sites\Console\Commands\SitesSnapshotParityCommand;
use App\Modules\Suppliers\Console\Commands\SuppliersPresetsImportCommand;
use App\Modules\Suppliers\Console\Commands\SuppliersPriceReadCommand;
use App\Modules\Suppliers\Console\Commands\SuppliersSyncApplyCommand;
use App\Modules\Suppliers\Console\Commands\SuppliersSyncPreviewCommand;
use App\Support\DateInput;
use App\Support\Migrations\PendingMigrations;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // P-369: "at night" is counted on the clock of the shop, so the whole SCHEDULE is read in that
        // zone, not one task of it: Illuminate\Foundation\Console\Kernel::scheduleTimezone() reads this
        // key, so every task gets the zone, including the next one someone adds. The zone itself still
        // lives in one place (config/shop.php, through ShopTime), and `app.timezone` stays UTC, which is
        // the zone time is STORED in. Set here rather than in config/app.php: a config file cannot read
        // another one, and a second literal would be a second source.
        config(['app.schedule_timezone' => ShopTime::zone()]);

        // M-15: on dev `migrate` runs only with --path. Replacing the binding rather
        // than adding a command keeps every option of the original and leaves no second
        // `migrate` to pick the wrong one from.
        $this->app->extend(
            MigrateCommand::class,
            fn ($command, $app) => new DevGuardedMigrateCommand($app['migrator'], $app[Dispatcher::class])
        );

        // Bound to an interface so E-01's ETL tests can swap in fixture
        // data instead of the real legacy_prokat connection.
        $this->app->bind(LegacyCatalogueSource::class, LegacyCatalogueRepository::class);
        // Same reasoning, E-06: docs/tasks/E-06-product-variants-etl.md.
        $this->app->bind(LegacyVariantSource::class, LegacyVariantRepository::class);
        // Same reasoning, P-89: docs/tasks/P-89-features-etl.md.
        $this->app->bind(LegacyFeatureSource::class, LegacyFeatureRepository::class);
        // Same reasoning, P-92: docs/tasks/P-92-product-tags-keywords.md.
        $this->app->bind(LegacyTagSource::class, LegacyTagRepository::class);
        // Same reasoning, P-308: docs/tasks/P-308-the-static-pages-have-no-table.md.
        $this->app->bind(LegacyPageSource::class, LegacyPageRepository::class);
        // P-313, same reasoning: docs/tasks/P-313-the-blog-data.md.
        $this->app->bind(LegacyBlogSource::class, LegacyBlogRepository::class);
        // Same reasoning, P-309.
        $this->app->bind(LegacyCollectionSource::class, LegacyCollectionRepository::class);
        // Same reasoning, E-07: docs/tasks/E-07-product-images-etl.md.
        $this->app->bind(LegacyImageSource::class, LegacyImageRepository::class);
        // Not an interface binding: LegacyImageFileLocator is filesystem-only
        // (no DB connection to swap), so tests construct it directly against
        // a fixture directory instead of relying on this binding. Only the
        // container path (config('legacy.images_path'), read-only mount —
        // compose.yaml) needs resolving here.
        $this->app->bind(LegacyImageFileLocator::class, fn () => new LegacyImageFileLocator(config('legacy.images_path')));
        // Same reasoning, its E-08 sibling (docs/tasks/E-08-images-from-derivatives.md):
        // config('legacy.images_public_path') is the only container-specific
        // bit; tests construct LegacyImageDerivativeLocator directly against
        // a fixture directory instead.
        $this->app->bind(LegacyImageDerivativeLocator::class, fn () => new LegacyImageDerivativeLocator(config('legacy.images_public_path')));
        // P-51: category pictures, same two-part shape (database behind an
        // interface, files behind a path-only class).
        $this->app->bind(LegacyCategoryImageSource::class, LegacyCategoryImageRepository::class);
        // Same reasoning, P-90: docs/tasks/P-90-category-fields.md.
        $this->app->bind(LegacyCategoryFieldsSource::class, LegacyCategoryFieldsRepository::class);
        // P-55: clients ETL reads both legacy databases.
        $this->app->bind(LegacyContactSource::class, LegacyContactRepository::class);
        // P-59: orders ETL reads the legacy prokat database.
        $this->app->bind(LegacyOrderSource::class, LegacyOrderRepository::class);
        // P-91: status captions, read once per request.
        $this->app->scoped(OrderStatusLabels::class);
        // P-178: the board's letters and legend words, read once per request.
        $this->app->scoped(BoardMarks::class);
        $this->app->scoped(CurrentShopSetting::class);
        $this->app->scoped(HistoricalPeak::class);
        $this->app->bind(LegacyCategoryImageFiles::class, fn () => new LegacyCategoryImageFiles(config('legacy.wa_data_path')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /*
         * P-673 (ADR 0041): our own admin strings live in `lang/admin/{uk,en,de}.json`, keyed by the
         * Ukrainian text itself, so that a call site still reads `__('Товари')` and no key has to be
         * invented for 394 labels.
         *
         * A second path rather than `lang/uk.json`: that file is keyed by ENGLISH source strings (the
         * framework's mail lines), and two key languages in one file would be a riddle for whoever
         * opens it next. `addJsonPath` merges both, and the two key sets cannot collide.
         *
         * `lang/admin/uk.json` maps every key to ITSELF. Measured, not assumed: a JSON key that no file
         * holds comes back AS THE KEY, the English fallback does not step in (`__('НемаТакогоКлюча')`
         * in `uk` returns that very string, 18.12), so Ukrainian would read correctly even with no
         * Ukrainian file at all. The file is there to be the INVENTORY - the one written list of our
         * admin strings, which `AdminStringsAreTranslatedTest` holds `en` and `de` to. Without it
         * «which strings exist» would be answerable only by grepping 84 files, which is the state this
         * card ends.
         */
        Lang::addJsonPath(base_path('lang/admin'));

        // P-280: every date field of the admin opens its calendar from a click anywhere in it.
        DateInput::registerDefaults();

        // P-67 / ADR 0028: the Filament resources of personal data ask these.
        Gate::policy(Client::class, ClientPolicy::class);
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(OrderStatusLabel::class, OrderStatusLabelPolicy::class);
        // P-101: the fleet register.
        Gate::policy(FleetUnit::class, FleetUnitPolicy::class);
        Gate::policy(RentalBooking::class, RentalBookingPolicy::class);
        // P-168: the deposits of clients.
        Gate::policy(Deposit::class, DepositPolicy::class);

        // P-209: a migration that waits is said in words above every admin page, for the people
        // who may do something about it; the cost and the cache are PendingMigrations' business.
        Event::listen(MigrationsEnded::class, fn () => $this->app->make(PendingMigrations::class)->forget());
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_START, function (): string {
            if (! auth()->user()?->hasFullAccess()) {
                return '';
            }
            $names = $this->app->make(PendingMigrations::class)->names();

            return $names === [] ? '' : view('filament.partials.pending-migrations', ['names' => $names])->render();
        });

        // P-286: the lines of the lists are one choice of the owner. The default writes nothing (not one rule of
        // admin-base.css then applies); the other three write a hidden marker the CSS reads with `body:has(...)`.
        FilamentView::registerRenderHook(PanelsRenderHook::BODY_START, function (): string {
            if (auth()->user() === null) {
                return '';
            }
            $grid = $this->app->make(CurrentShopSetting::class)->listGrid();

            return in_array($grid, [RentalShopSetting::GRID_BOTH, RentalShopSetting::GRID_COLS, RentalShopSetting::GRID_NONE], true)
                ? '<div hidden data-adm-grid="'.e($grid).'"></div>'
                : '';
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                DevLoginLinkCommand::class,
                NovaPoshtaLoadCommand::class,
                LegacyDbOriginCommand::class,
                SeoBaselineCommand::class,
                SeoBaselineCompareCommand::class,
                SitesSnapshotContentCommand::class,
                SitesSnapshotParityCommand::class,
                SitesSitemapVerifyCommand::class,
                SitesHiddenProductsCollectCommand::class,
                SitesHiddenProductsVerifyCommand::class,
                RentalCatalogueImportCommand::class,
                RentalCatalogueVerifyCommand::class,
                RentalCatalogueVariantsImportCommand::class,
                OrdersPruneVanishedCommand::class,
                RentalCatalogueVariantsVerifyCommand::class,
                RentalCatalogueFeaturesImportCommand::class,
                RentalCatalogueFeaturesVerifyCommand::class,
                RentalCatalogueTagsImportCommand::class,
                RentalCatalogueSlugsVerifyCommand::class,
                RentalCatalogueTagsVerifyCommand::class,
                ContentPagesImportCommand::class,
                ContentPagesVerifyCommand::class,
                ContentBlogImportCommand::class,
                ContentBlogVerifyCommand::class,
                RentalCatalogueCollectionsImportCommand::class,
                RentalCatalogueCollectionsVerifyCommand::class,
                RentalCatalogueImagesImportCommand::class,
                RentalCatalogueImagesVerifyCommand::class,
                RentalCatalogueLanguageGuardCommand::class,
                RentalCatalogueImagesMarkRemovedCommand::class,
                RentalCatalogueImagesPruneOrphansCommand::class,
                RentalCatalogueRepairCategorySeedCommand::class,
                RentalCatalogueIconsAssignCommand::class,
                RentalCatalogueShortNamesFillCommand::class,
                RentalCatalogueCategoryImagesImportCommand::class,
                RentalCatalogueCategoryImagesVerifyCommand::class,
                RentalCatalogueCategoryFieldsImportCommand::class,
                RentalCatalogueCategoryFieldsVerifyCommand::class,
                RentalCatalogueVerifyAllCommand::class,
                RentalCataloguePruneNonRentalCommand::class,
                RentalFleetReadSheetCommand::class,
                RentalFleetReadSheetBookingsCommand::class,
                RentalFleetApplySheetCommand::class,
                RentalDemoStatesCommand::class,
                ClientsImportCommand::class,
                ClientsPhoneGroupsCommand::class,
                ClaimsReachCommand::class,
                MailCheckCommand::class,
                ClientsVerifyCommand::class,
                OrdersImportCommand::class,
                OrdersVerifyCommand::class,
                SuppliersPresetsImportCommand::class,
                SuppliersPriceReadCommand::class,
                SuppliersSyncPreviewCommand::class,
                SuppliersSyncApplyCommand::class,
            ]);
        }

        // docs/tasks/P-10-catalogue-tree-styles.md, ADR 0019: there is no
        // module service provider (none exists anywhere in app/Modules), so
        // this registration sits beside the module commands above rather
        // than inventing a new per-module bootstrapping mechanism. Published
        // by `filament:assets` (composer runs it via `filament:upgrade` on
        // `post-autoload-dump`) to public/css/app/rental-catalogue-tree.css.
        FilamentAsset::register(
            collect(self::ADMIN_STYLESHEETS)
                // docs/tasks/P-18-variants-block.md, ADR 0019: the variants
                // block's own stylesheet is registered the same way as the
                // tree's.
                ->map(fn (string $file, string $id) => Css::make($id, resource_path($file)))
                ->values()
                ->all()
        );

        // P-502: the first script this panel registers, and it is registered the same way the
        // stylesheets are. It builds the contents of a long "Проєкт" page from the headings that are
        // actually drawn - half of the Розробка screen does not exist while a card is open, so a list
        // written beside it would be wrong in half the states. No library and no build step
        // (ADR 0019, ADR 0033); `filament:assets` publishes it to public/js/filament/.
        FilamentAsset::register([
            Js::make('admin-toc', resource_path('js/filament/admin-toc.js')),
        ]);

        // ADR 0019, "Пастка: адреса файлу не змінюється, коли змінюється
        // файл" (found on P-20): without this, `Css::getHref()` versions our
        // stylesheets with **Filament's** version —
        // `…/rental-catalogue-variants.css?v=5.8.4.0` — which does not move
        // when our file does. `filament:assets` rewrote public/css/app/, the
        // URL stayed identical, and a browser that had opened the admin
        // before kept serving the old copy from cache: PHP changes applied,
        // CSS changes silently did not, so the screen looked half-fixed.
        //
        // The version is a digest of the files' own contents, so the URL
        // moves exactly when the CSS does. It is one version for every
        // `package: 'app'` asset (Filament keeps a single app version), so
        // editing either stylesheet busts both — they are 8 and 16 KB, and a
        // shared version is worth more than a saved request.
        FilamentAsset::appVersion(self::adminStylesheetsVersion());
    }

    /**
     * Our own Filament stylesheets, `id => path relative to resources/`.
     * ADR 0019: plain CSS files with their own class prefix, registered as
     * Filament assets — the panel loads no Tailwind build.
     *
     * @var array<string, string>
     */
    private const ADMIN_STYLESHEETS = [
        // Panel-wide, screen-agnostic (P-21: the `[x-cloak]` rule Alpine
        // needs before it boots).
        'admin-base' => 'css/filament/admin-base.css',
        'rental-catalogue-tree' => 'css/filament/rental/catalogue-tree.css',
        'rental-catalogue-variants' => 'css/filament/rental/catalogue-variants.css',
        // P-28 (docs/tasks/P-28-gallery-editing.md): the gallery's own
        // hand-editing controls (upload/replace/remove/reorder/assign) —
        // its own file, not an addition to catalogue-variants.css, per that
        // card's own boundary.
        'rental-catalogue-gallery-editing' => 'css/filament/rental/catalogue-gallery-editing.css',
        // P-60 (docs/tasks/P-60-orders-admin.md): the read-only order list and
        // card. Its own file for the same reason the gallery has one — this
        // registry is per file, and an orders screen is not a rental one.
        'orders-order-card' => 'css/filament/orders/order-card.css',
        // P-148: the lines block of the order forms. Own file and `adm-ord-` prefix.
        'orders-order-form' => 'css/filament/orders/order-form.css',
        // P-61: the read-only client card. Own file, same reason as the order card.
        'customers-client-card' => 'css/filament/customers/client-card.css',
        // P-81: the Розробка screen. Own file and `dev-` prefix; it is not a business screen.
        'development' => 'css/filament/development.css',
        // P-147: the "Як працює прокат" page. Own file and `adm-how-` prefix.
        'how-rental-works' => 'css/filament/how-rental-works.css',
        // P-380: the page "Як влаштований проєкт". Own file and `adm-arch-` prefix.
        'how-it-is-built' => 'css/filament/how-it-is-built.css',
        // P-383: the page "Інструкція нового проекту". Own file and `adm-np-` prefix.
        'new-project' => 'css/filament/new-project.css',
        // P-502: the contents of a long page of the "Проєкт" group. Own file and `adm-toc-` prefix;
        // it must not live in admin-base.css, whose own rules it would break.
        'toc' => 'css/filament/toc.css',
        // P-102: the occupancy board. Own file and `occ-` prefix.
        'rental-occupancy-board' => 'css/filament/rental/occupancy-board.css',
        // P-115: the height of the category list on the board-tab form. Own file, one screen.
        'rental-board-groups' => 'css/filament/rental/board-groups.css',
        // P-151: the rental settings page. Own file and `adm-set-` prefix.
        'rental-shop-settings' => 'css/filament/rental/shop-settings.css',
        // P-171: the capacity list, readable across a row. Own file and `adm-cap-` prefix.
        'rental-model-capacity' => 'css/filament/rental/model-capacity.css',
        // P-189: the issuance row fits the screen — the rare columns stay narrow. Own file and `adm-iss-` prefix.
        'rental-issuance-row' => 'css/filament/rental/issuance-row.css',
        // P-280: a row of filters sized by content (journal, lost demand). Own file and `adm-filt-` prefix.
        'admin-filters' => 'css/filament/admin-filters.css',
        // P-301: the read-only screen of the characteristics. Own file and `adm-attr-` prefix.
        'rental-catalogue-attributes' => 'css/filament/rental/catalogue-attributes.css',
        // P-354: the state of the Nova Poshta directory. Own file and `adm-np-` prefix.
        'delivery-directory' => 'css/filament/delivery/directory.css',
    ];

    /**
     * A digest of what our stylesheets actually contain, for the `?v=` on
     * their URLs. Hashes the source files rather than the published copies
     * in public/css/app/: `filament:assets` copies them verbatim, and the
     * source is the one that always exists — the published copy is
     * gitignored and may be missing until composer's `post-autoload-dump`
     * runs. A file that has gone missing contributes its name only, so this
     * never throws on a half-installed checkout.
     */
    private static function adminStylesheetsVersion(): string
    {
        $digest = collect(self::ADMIN_STYLESHEETS)
            ->map(function (string $file, string $id): string {
                $path = resource_path($file);

                return $id.':'.(is_file($path) ? (md5_file($path) ?: '') : '');
            })
            ->implode('|');

        return substr(md5($digest), 0, 12);
    }
}
