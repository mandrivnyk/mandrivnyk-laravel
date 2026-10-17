<?php

namespace App\Modules\Sites;

use App\Modules\Sites\Http\Middleware\RedirectToTrailingSlash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * P-304 (ADR 0004): the storefront module. It registers `routes/prokat.php` on the storefront's
 * own host and nothing else; the admin never goes through here.
 *
 * Only the trailing-slash middleware runs on these routes. There is no session, cookie or CSRF
 * layer yet: a page that needs one (cart, checkout) adds it in its own card, so a catalogue page
 * stays cacheable and, above all, never writes to the database just by being opened.
 */
class SitesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware([RedirectToTrailingSlash::class])
            ->domain((string) config('sites.prokat.host'))
            ->group(base_path('routes/prokat.php'));
    }
}
