<?php

namespace App\Modules\Sites\Http\Middleware;

use App\Modules\Sites\Support\ContentLocale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR 0009: the language comes from the URL prefix and from nothing else - not the browser's
 * Accept-Language, not a cookie - so one address always answers in one language and the index
 * sees stable pages. `routes/prokat.php` registers the same routes once per language and passes
 * the language here as the middleware parameter.
 */
class SetStorefrontLocale
{
    public function handle(Request $request, Closure $next, string $locale): Response
    {
        // Put back afterwards: the language belongs to this request. In production a request is a
        // whole process and it makes no difference; where one process serves several (tests, a
        // worker) a storefront page must not leave the admin or the next request in its language.
        $previous = app()->getLocale();
        $previousFallback = app()->getFallbackLocale();

        app()->setLocale($locale);

        // P-676: and the words of the INTERFACE fall back to the default language, not to the
        // framework's `en`. Measured 18.12: under `de`, `__('sites.menu.home')` returned the key
        // itself - `lang/de` does not exist and `app.fallback_locale` is `en`, which has no
        // directory either - so a German page would have printed «sites.menu.home» in its menu.
        // Here and not in `config/app.php`: the admin's own words are JSON files that do not fall
        // back at all (P-673), and `.env` sets the application's fallback on every machine.
        app()->setFallbackLocale(ContentLocale::default());

        try {
            return $next($request);
        } finally {
            app()->setLocale($previous);
            app()->setFallbackLocale($previousFallback);
        }
    }
}
