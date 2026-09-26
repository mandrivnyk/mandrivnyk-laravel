<?php

namespace App\Providers;

use App\Modules\Rental\Console\Commands\RentalCatalogueImagesImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueImagesVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueVariantsImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueVariantsVerifyCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueVerifyCommand;
use App\Modules\Rental\Etl\LegacyCatalogueRepository;
use App\Modules\Rental\Etl\LegacyCatalogueSource;
use App\Modules\Rental\Etl\LegacyImageDerivativeLocator;
use App\Modules\Rental\Etl\LegacyImageFileLocator;
use App\Modules\Rental\Etl\LegacyImageRepository;
use App\Modules\Rental\Etl\LegacyImageSource;
use App\Modules\Rental\Etl\LegacyVariantRepository;
use App\Modules\Rental\Etl\LegacyVariantSource;
use App\Modules\Seo\Console\Commands\SeoBaselineCommand;
use App\Modules\Seo\Console\Commands\SeoBaselineCompareCommand;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Bound to an interface so E-01's ETL tests can swap in fixture
        // data instead of the real legacy_prokat connection.
        $this->app->bind(LegacyCatalogueSource::class, LegacyCatalogueRepository::class);
        // Same reasoning, E-06: docs/tasks/E-06-product-variants-etl.md.
        $this->app->bind(LegacyVariantSource::class, LegacyVariantRepository::class);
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                SeoBaselineCommand::class,
                SeoBaselineCompareCommand::class,
                RentalCatalogueImportCommand::class,
                RentalCatalogueVerifyCommand::class,
                RentalCatalogueVariantsImportCommand::class,
                RentalCatalogueVariantsVerifyCommand::class,
                RentalCatalogueImagesImportCommand::class,
                RentalCatalogueImagesVerifyCommand::class,
            ]);
        }

        // docs/tasks/P-10-catalogue-tree-styles.md, ADR 0019: there is no
        // module service provider (none exists anywhere in app/Modules), so
        // this registration sits beside the module commands above rather
        // than inventing a new per-module bootstrapping mechanism. Published
        // by `filament:assets` (composer runs it via `filament:upgrade` on
        // `post-autoload-dump`) to public/css/app/rental-catalogue-tree.css.
        FilamentAsset::register([
            Css::make('rental-catalogue-tree', resource_path('css/filament/rental/catalogue-tree.css')),
            // docs/tasks/P-18-variants-block.md, ADR 0019: same reasoning as
            // the tree's own registration above.
            Css::make('rental-catalogue-variants', resource_path('css/filament/rental/catalogue-variants.css')),
        ]);
    }
}
