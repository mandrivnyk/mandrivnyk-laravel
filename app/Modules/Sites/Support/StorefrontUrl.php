<?php

namespace App\Modules\Sites\Support;

/**
 * Builds storefront addresses: language prefix (ADR 0009), slashes at both ends and one trailing
 * slash (ADR 0006).
 *
 * ADR 0006 proposed `URL::formatPathUsing` for the trailing slash. It cannot do it on this
 * Laravel: `UrlGenerator::format()` ends in `trim($root.$path, '/')`, so the slash the callback
 * adds is trimmed straight back off (proved in StorefrontUrlTest). Storefront addresses are
 * therefore built here, not with `route()`; the route names exist only for the router.
 *
 * A slug is written byte for byte as stored (case, `--`, a trailing `-`) and only percent-encoded.
 */
final class StorefrontUrl
{
    /**
     * @param  string  $locale  `uk` or `ru`
     * @param  string  $tail  e.g. `category/some-slug`, or `` for the home page
     */
    public static function path(string $locale, string $tail = ''): string
    {
        $prefix = (string) config("sites.locales.{$locale}");

        $segments = array_filter(
            [$prefix, ...array_map('rawurlencode', $tail === '' ? [] : explode('/', $tail))],
            static fn (string $segment) => $segment !== '',
        );

        return '/'.implode('/', $segments).($segments === [] ? '' : '/');
    }

    public static function catalogue(string $locale, string $kind, string $slug): string
    {
        return self::path($locale, $kind.'/'.$slug);
    }

    /**
     * P-320: a blog address - `/news/`, `/news/<post-slug>/` - which carries NO language prefix: the
     * blog of a language lives at its own root segment (config sites.blogs).
     */
    public static function blog(string $locale, ?string $postSlug = null): string
    {
        $segments = [(string) config("sites.blogs.{$locale}.path")];
        if ($postSlug !== null) {
            $segments[] = $postSlug;
        }

        return '/'.implode('/', array_map('rawurlencode', $segments)).'/';
    }

    /**
     * P-677: the same page in the languages given - what a record is advertised in
     * ({@see ContentLocale::advertisedIn()}).
     *
     * @param  list<string>  $locales
     * @return array<string, string>
     */
    public static function inLocales(array $locales, string $tail = ''): array
    {
        $paths = [];
        foreach ($locales as $locale) {
            $paths[$locale] = self::path($locale, $tail);
        }

        return $paths;
    }

    /**
     * P-676: every language with pages of ITS OWN - which after that card is not every served
     * language. de and en answer, and are not listed here: this is what hreflang, the language
     * switcher and the sitemap are built from, and a borrowing language advertised as a German
     * version of a page it serves in Ukrainian would be a lie in machine-readable form (P-677
     * decides what they advertise).
     *
     * @return array<string, string> language => path, for the page whose tail is `$tail`
     */
    public static function inEveryLocale(string $tail = ''): array
    {
        $paths = [];
        foreach (ContentLocale::withOwnPages() as $locale) {
            $paths[$locale] = self::path($locale, $tail);
        }

        return $paths;
    }
}
