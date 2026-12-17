<?php

namespace App\Http\Middleware;

use App\Models\User;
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
 * instead of a constant here - read from the one place that declares it.
 *
 * P-672: and a signed-in member of staff gets THEIR choice instead
 * (`users.locale`, validated against `config('locales.admin')` by
 * `User::adminLocale()`). Nobody signed in - the login page, a guest hitting
 * a panel address - still gets the default, which is why this reads the
 * request's user rather than demanding one.
 *
 * It therefore runs AFTER the session middleware, not first as P-97 had it:
 * `$request->user()` resolves through the session guard, and before
 * `StartSession` there is no session to resolve it from. The login page is
 * still in the default language, so what P-97's comment protected is intact.
 */
class SetAdminLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        app()->setLocale($user instanceof User ? $user->adminLocale() : (string) config('locales.default'));

        return $next($request);
    }
}
