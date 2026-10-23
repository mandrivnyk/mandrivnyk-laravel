<?php

namespace App\Modules\Sites;

use App\Modules\Sites\Http\Middleware\RedirectToTrailingSlash;
use App\Modules\Sites\Http\Middleware\StartSessionWhereCookieIs;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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

        // P-423: attempts at the buyer's account - sign-in, registration, both letters. Five a minute for one address
        // from one place AND one kind of attempt: the guesser is slowed, a household behind one address is not shut
        // out, and a buyer who registered, mistyped once and asked for a new password is not counted as one guesser.
        RateLimiter::for('customer-account', fn (Request $request) => Limit::perMinute(5)->by(
            $request->route()?->getName().'|'.mb_strtolower((string) $request->input('email')).'|'.$request->ip(),
        ));

        // P-426: naming numbers is slowed per account, not per address typed: the number is what a guesser changes.
        RateLimiter::for('customer-claim', fn (Request $request) => Limit::perMinute(5)->by('account:'.(string) $request->user('customer')?->getAuthIdentifier().'|'.$request->ip()));

        // P-433 / ADR 0037: the session joins a catalogue page only where the visitor's cookie already is.
        Route::middleware([RedirectToTrailingSlash::class, StartSessionWhereCookieIs::class])
            ->domain((string) config('sites.prokat.host'))
            ->group(base_path('routes/prokat.php'));
    }
}
