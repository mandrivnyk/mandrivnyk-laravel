<?php

namespace App\Modules\Sites\Support;

/**
 * The `hreflang` set of a page: every language plus `x-default`, which is the Ukrainian address
 * (ADR 0009, measured on the production snapshot: `x-default` equals `uk` on 448 of 448).
 *
 * Production prints it on 448 of 451 pages. The three that lack it lack it on purpose and must
 * not "get fixed": {@see self::OMITTED_ON}. These pages (two static/blog ones and the privacy
 * policy) do not exist in the frame yet; when their cards add them, they ask this class and
 * inherit the rule instead of re-deciding it.
 */
final class Hreflang
{
    /** Addresses (as in the snapshot, Ukrainian form) that never print hreflang. */
    public const OMITTED_ON = [
        '/news/travel-extreme-ukrainskiy-proizvoditel-snaryazheniya/',
        '/privacy-policy/',
        '/turistichniy-prokat-mandrivnyk/u-gori-z-ryukzakom-ta-nametom-v-ukran-u-2025-rots-vikliki-ta-mozhlivost-v-umovakh-vonnogo-stanu/',
    ];

    /**
     * @param  array<string, string>  $paths  language => path of this same page
     * @return array<string, string>|null hreflang => absolute URL, or null when the page prints none
     */
    public static function for(array $paths, string $root): ?array
    {
        foreach ($paths as $path) {
            if (in_array($path, self::OMITTED_ON, true)) {
                return null;
            }
        }

        $set = [];
        foreach ($paths as $locale => $path) {
            $set[$locale] = rtrim($root, '/').$path;
        }
        // P-364: `x-default` is the Ukrainian address; a page that has no Ukrainian one (a manager saved only the
        // Russian text) names no `x-default` - none is invented, and no other language is passed off as it.
        $default = (string) config('sites.default_locale');
        if (isset($set[$default])) {
            $set['x-default'] = $set[$default];
        }

        return $set;
    }
}
