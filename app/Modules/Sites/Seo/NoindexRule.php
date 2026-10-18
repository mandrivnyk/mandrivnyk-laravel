<?php

namespace App\Modules\Sites\Seo;

/**
 * P-344: the pages production keeps out of search, by their address. The rule is the theme's, one
 * condition for two kinds of page (`wa-data/public/shop/themes/supreme/head.html`, lines 6-8):
 *
 *     strpos(currentUrl, '/brand/') !== false || strpos(currentUrl, '/tag/') !== false
 *       -> <meta name="robots" content="noindex,follow">
 *
 * **`noindex,follow`, not `nofollow`:** the links of such a page are still followed, so the
 * products it lists are reached. Writing `noindex,nofollow` would be a change, not a port.
 *
 * The address is the one with the language prefix (`/ru/tag/...`), as legacy's `currentUrl` is. The brand
 * page is another card's; it asks this class and inherits the rule instead of writing it a second time.
 */
final class NoindexRule
{
    public const DIRECTIVE = 'noindex,follow';

    public static function for(string $path): string|false
    {
        return str_contains($path, '/brand/') || str_contains($path, '/tag/') ? self::DIRECTIVE : false;
    }
}
