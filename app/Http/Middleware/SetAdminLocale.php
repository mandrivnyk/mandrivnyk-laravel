<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P-97: the admin panel speaks Ukrainian, on purpose and on every request.
 *
 * The language lives on the panel rather than in config/app.php because the
 * storefronts will be bilingual (ADR 0009) and will choose app.locale per
 * request; the admin has no language switch and must not follow them.
 * Filament adds the panel's middleware to Livewire's persistent set, so the
 * same locale holds on its component updates, not just on page loads.
 */
class SetAdminLocale
{
    public const LOCALE = 'uk';

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(self::LOCALE);

        return $next($request);
    }
}
