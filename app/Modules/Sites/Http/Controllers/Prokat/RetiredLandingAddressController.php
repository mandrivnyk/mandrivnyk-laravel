<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Support\RetiredLandingAddresses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * P-319: an old address of a landing goes with one 301 to the landing of P-321, as legacy's
 * `.htaccess` does (see {@see RetiredLandingAddresses} for the two kinds of rule).
 */
class RetiredLandingAddressController extends StorefrontController
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $target = RetiredLandingAddresses::targetOf($request->getPathInfo());
        if ($target === null) {
            return NotFoundController::response($request);
        }

        $query = $request->getQueryString();

        return redirect()->to($request->getSchemeAndHttpHost().$target.($query !== null ? '?'.$query : ''), 301);
    }
}
