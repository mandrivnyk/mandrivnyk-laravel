<?php

namespace App\Modules\Sites\Http\Middleware;

use Closure;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;

/**
 * P-433 / ADR 0037: the session of the storefront starts where the visitor's cookie already is.
 *
 * A page of the catalogue has no session (SitesServiceProvider, P-341): opening it sets no cookie and writes nothing.
 * The header, though, has to know who is signed in, and the way out is a POST that needs the token of a session. So
 * a page gets the session layer here only when the request already carries the session cookie - which a buyer
 * has once he put a line in the cart or signed in (and sign-in is impossible without it). A visitor with no cookie
 * goes through untouched: no `Set-Cookie`, no Redis write. No new cookie is given to anybody.
 *
 * Not for the routes that already carry the session group of their own (the session would start twice), nor for
 * what is not a page: the calculator and every other POST, the sitemap, robots.txt, the Nova Poshta lists.
 *
 * There is no cache of responses on the storefront today. The day there is one, a page that now depends on the
 * cookie needs `Vary: Cookie`, and that belongs to the cache, not here.
 */
class StartSessionWhereCookieIs
{
    private const NOT_PAGES = ['prokat.sitemap', 'prokat.robots', 'prokat.nova-poshta.cities', 'prokat.nova-poshta.branches'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->wanted($request)) {
            return $next($request);
        }

        return (new Pipeline(app()))->send($request)
            ->through([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class])
            ->then($next);
    }

    private function wanted(Request $request): bool
    {
        if (! $request->isMethodSafe() || ! $request->cookies->has((string) config('session.cookie'))) {
            return false;
        }

        $route = $request->route();
        if ($route === null || in_array($route->getName(), self::NOT_PAGES, true)) {
            return false;
        }

        return array_intersect(['prokat.cart', 'prokat.cart.write'], $route->gatherMiddleware()) === [];
    }
}
