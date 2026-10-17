<?php

namespace App\Modules\Sites\Http\Middleware;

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
        app()->setLocale($locale);

        try {
            return $next($request);
        } finally {
            app()->setLocale($previous);
        }
    }
}
