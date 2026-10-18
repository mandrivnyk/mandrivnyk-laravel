<?php

namespace App\Modules\Sites\Support;

/**
 * P-336: `/robots.txt` of the rental storefront. The six prohibitions are production's file
 * (legacy/prokat/robots.txt) line for line: the account, the checkout and the cart, in both languages. The
 * paths do not exist here yet (the sale is a stage of its own); they are forbidden now so that nobody has to
 * remember to. The `Sitemap:` line takes the host of the request - the storefront answers on more than one name.
 */
final class RobotsTxt
{
    public const DISALLOWED = ['/my/', '/checkout/', '/cart/', '/ru/my/', '/ru/checkout/', '/ru/cart/'];

    public static function render(string $root): string
    {
        $lines = ['User-agent: *'];
        foreach (self::DISALLOWED as $path) {
            $lines[] = 'Disallow: '.$path;
        }

        return implode("\n", $lines)."\n\nSitemap: ".rtrim($root, '/')."/sitemap.xml\n";
    }
}
