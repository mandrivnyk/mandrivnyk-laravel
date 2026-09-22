<?php

namespace App\Providers;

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
        //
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
            ]);
        }
    }
}
