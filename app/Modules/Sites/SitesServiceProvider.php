<?php

namespace App\Modules\Sites;

use App\Modules\Sites\Http\Middleware\RedirectToTrailingSlash;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * P-304 (ADR 0004): the storefront module. It registers `routes/prokat.php` on the storefront's
 * own host and nothing else; the admin never goes through here.
 *
 * Only the trailing-slash middleware runs on these routes. There is no session, cookie or CSRF
 * layer on the group: a page that needs one adds it in its own card, so a catalogue page stays
 * cacheable and, above all, never writes to the database just by being opened.
 *
 * P-341: the cart is the first such page. Its routes - and only they - carry the middleware group
 * `prokat.cart` (cookies and the session). `prokat.cart.write` adds the CSRF check, for the two
 * forms that live on the cart page itself (change the quantity, remove a line). Adding a line is
 * the exception, on purpose: it is posted from a product page, which has no session and so no token
 * to give (a token would need a cookie on every product page), and a forged add only puts a line
 * into the visitor's own cart. The calculator (P-340) stays outside the session and CSRF as it was.
 */
class SitesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $session = [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class];
        Route::middlewareGroup('prokat.cart', $session);
        Route::middlewareGroup('prokat.cart.write', [...$session, PreventRequestForgery::class]);

        Route::middleware([RedirectToTrailingSlash::class])
            ->domain((string) config('sites.prokat.host'))
            ->group(base_path('routes/prokat.php'));
    }
}
