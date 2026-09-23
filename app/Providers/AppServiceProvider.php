<?php

namespace App\Providers;

use App\Modules\Rental\Console\Commands\RentalCatalogueImportCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueVerifyCommand;
use App\Modules\Rental\Etl\LegacyCatalogueRepository;
use App\Modules\Rental\Etl\LegacyCatalogueSource;
use App\Modules\Seo\Console\Commands\SeoBaselineCommand;
use App\Modules\Seo\Console\Commands\SeoBaselineCompareCommand;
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
            ]);
        }
    }
}
