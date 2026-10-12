<?php

namespace App\Http\Controllers;

use App\Access\DevLogin\DevLoginLinks;
use App\Access\DevLogin\DevLoginPlace;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

/**
 * P-247: the one-time link lands here. The token travels in the QUERY, not in the path, and is read from
 * the request object instead of being a method argument: a route parameter would be passed to this method,
 * and where PHP keeps exception arguments it prints the first 15 characters of each string into a stack
 * trace, i.e. into laravel.log. This container has `zend.exception_ignore_args=On`, so traces carry no
 * arguments at all and no test can tell the two shapes apart here (measured: a variant passing the token
 * down as an argument stays green); the shape is kept as a defence for a php.ini that does not.
 * What IS tested: the whole URL and the token never reach the log, exception included.
 *
 * Refuses in one voice whether the token is unknown, spent or expired, so the page does not tell a guesser which.
 * Gives the user's own role and nothing more; no other login page is touched.
 */
class DevLoginController extends Controller
{
    public function __invoke(Request $request, DevLoginLinks $links): RedirectResponse
    {
        // Second line only: the route is not registered outside the place at all.
        abort_unless(DevLoginPlace::here(), 404);

        $token = $request->query('t');
        $user = is_string($token) ? $links->redeem($token, $request->ip()) : null;

        abort_if($user === null, 403, 'Посилання недійсне: невідоме, вже використане або протерміноване.');

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect('/admin');
    }
}
