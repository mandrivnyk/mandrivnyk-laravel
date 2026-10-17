<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The storefront's own 404: a real page in the frame, `noindex`, with no canonical and no
 * hreflang - exactly what production prints for an unknown address (snapshot record for
 * `/seo-baseline-check-nonexistent-page/`).
 */
class NotFoundController extends StorefrontController
{
    public function __invoke(Request $request): Response
    {
        return self::response($request);
    }

    public static function response(Request $request): Response
    {
        $root = $request->getSchemeAndHttpHost();

        return response()->view('sites.prokat.errors.404', [
            'switch' => [
                'uk' => $root.'/',
                'ru' => $root.'/ru/',
            ],
        ], 404);
    }
}
