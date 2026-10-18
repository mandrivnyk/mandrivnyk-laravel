<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Sites\Support\RetiredTagAddresses;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * P-345: `/brand/<name>/` (both languages) - the archives that production sends to a category with
 * one 301 (see {@see RetiredTagAddresses}). The category is in the language asked, and no query
 * string travels: legacy's handler redirects to the bare category address. There is no brand page,
 * so any other brand is a 404.
 *
 * The TAG half of the same rule lives in {@see TagController}, which asks {@see self::forTag()}
 * FIRST: in legacy the redirect runs inside the tag page (`frontend_search`), before it prints.
 */
class RetiredTagAddressController extends StorefrontController
{
    public function __invoke(Request $request, string $brand): Response|RedirectResponse
    {
        return self::redirectTo($request, RetiredTagAddresses::brandTarget($brand)) ?? NotFoundController::response($request);
    }

    /** The 301 of a listed tag name, or null (an unlisted tag is the page of P-344). */
    public static function forTag(Request $request, string $tag): ?RedirectResponse
    {
        return self::redirectTo($request, RetiredTagAddresses::tagTarget($tag));
    }

    private static function redirectTo(Request $request, ?string $slug): ?RedirectResponse
    {
        // Legacy `categoryUrl()` gives nothing for a category that is not active: no redirect.
        if ($slug === null || ! CatalogueCategory::query()->where('slug', $slug)->where('is_active', true)->exists()) {
            return null;
        }

        return redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::catalogue(app()->getLocale(), 'category', $slug), 301);
    }
}
