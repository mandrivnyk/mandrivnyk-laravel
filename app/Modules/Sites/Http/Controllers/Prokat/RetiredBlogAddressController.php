<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Support\RetiredBlogAddresses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * P-318: an old address of a blog goes with one 301 to the blog of its own language, as legacy's
 * `.htaccess` does. Registered before the general `/ua/{rest}` rule
 * ({@see LegacyUkrainianPrefixController}), which would send `/ua/news/` to the Russian blog.
 */
class RetiredBlogAddressController extends StorefrontController
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        // The raw path, not the route parameter (which is decoded): a post slug moves byte for byte.
        $target = RetiredBlogAddresses::targetOf($request->getPathInfo());
        if ($target === null) {
            return NotFoundController::response($request);
        }

        $query = $request->getQueryString();

        return redirect()->to($request->getSchemeAndHttpHost().$target.($query !== null ? '?'.$query : ''), 301);
    }
}
