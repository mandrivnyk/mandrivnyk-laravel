<?php

namespace App\Modules\Sites\Http\Middleware;

use App\Modules\Sites\Support\StorefrontUrl;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P-423: a page for a signed-in buyer. The guard is `customer` and nothing else (staff sign in through `web`
 * and are strangers here), and an address that is not confirmed gets nothing even if a session somehow holds it:
 * ADR 0036 hands the history over by phone, so an unconfirmed address must never stand for a person.
 */
class EnsureCustomerAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('customer');
        $account = $guard->user();

        if ($account === null || ! $account->hasVerifiedEmail()) {
            if ($account !== null) {
                $guard->logout();
            }

            return redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::path(app()->getLocale(), 'account/login'), 303);
        }

        return $next($request)->header('Cache-Control', 'no-store, private');
    }
}
