<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P-97: the admin panel speaks one language, on purpose and on every request.
 *
 * The language lives on the panel rather than in config/app.php because the
 * storefronts are multilingual (ADR 0009) and choose app.locale per request;
 * the admin must not follow them. Filament adds the panel's middleware to
 * Livewire's persistent set, so the same locale holds on its component
 * updates, not just on page loads.
 *
 * P-671: which language that is now comes from `config('locales.default')`
 * instead of a constant here - the same Ukrainian, read from the one place
 * that declares it (ADR 0041). The panel's three interface languages are
 * `config('locales.admin')`; the switch that lets a member of staff pick one
 * is P-672, and until it exists every request stays on the default.
 */
class SetAdminLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale((string) config('locales.default'));

        return $next($request);
    }
}
