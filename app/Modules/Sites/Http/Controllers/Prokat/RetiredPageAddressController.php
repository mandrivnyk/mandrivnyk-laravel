<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Support\RetiredPageAddresses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * P-317: an old address of a static page (or `/ua`) goes with one 301 to its final address, as
 * legacy's `.htaccess` does. Registered before the general `/ua/{rest}` rule
 * ({@see LegacyUkrainianPrefixController}), which would strip the prefix and land on a Russian
 * slug at the root that is not there.
 */
class RetiredPageAddressController extends StorefrontController
{
    public function __invoke(Request $request, string $path): Response|RedirectResponse
    {
        $target = RetiredPageAddresses::targetOf($path);
        if ($target === null) {
            return NotFoundController::response($request);
        }

        $query = $request->getQueryString();

        return redirect()->to($request->getSchemeAndHttpHost().$target.($query !== null ? '?'.$query : ''), 301);
    }
}
