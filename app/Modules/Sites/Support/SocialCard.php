<?php

namespace App\Modules\Sites\Support;

use App\Modules\Rental\Images\ImageDerivativeService;
use Illuminate\Support\Facades\Storage;

/**
 * P-337: the `og:` and `twitter:` tags of a storefront page - the card a messenger unfolds when
 * a link is shared. Source of truth: the production theme (ADR 0034),
 * `wa-data/public/shop/themes/supreme/head.html:71-102` and `:166-190`. The size snapshot does not
 * record these tags, so the theme, not `docs/seo/*.json`, is what this class is checked against.
 *
 * **What production prints, by page type (measured on the theme, 2026-10-18).**
 * - everywhere: `og:locale`, `og:site_name` (`Mandrivnyk`), `og:locale:alternate`, and the four
 *   `twitter:` tags - `card` (`summary_large_image`), `title`, `description`, `image`;
 * - the home page only (`$action == 'default'`): `og:title`, `og:description`, `og:url`,
 *   `og:image`, `og:type` (`website`);
 * - a category: `og:title`, `og:description`, `og:image` (banner, then `params.img`, then logo);
 * - a product page: **none** of the five, only the always-printed ones - that is 7 tags.
 *
 * **Departure from production, deliberate (owner, 2026-10-18): a product page also prints
 * `og:title`, `og:description`, `og:url`, `og:type` and `og:image`.** Do not "fix" it back. The
 * theme itself computes a product photo for sharing (`$social_image`, which for
 * `$action == 'product'` with an `image_id` becomes `productImgUrl($product, '750x0')`) and then
 * hands it only to `twitter:image`. Nobody writes a branch whose single consumer is switched off
 * on purpose: it is an unfinished extension of the `og:` block, and Telegram and Facebook read
 * `og:` only, so a 1:1 port would give no card at all. We do not copy that gap.
 *
 * **Values are never invented.** The title is the page's `<title>`, the description the page's
 * meta description, `og:url` the canonical address, `og:locale` and the alternate come from the
 * same language set that `hreflang` prints ({@see Hreflang}). A tag without a value is not
 * printed - and that includes the image: production falls back to
 * `/wa-data/public/site/themes/supreme/img/logo.png`, which this application does not have
 * (no raster or vector file in `public/`; `favicon.ico` is not a picture a scraper reads), so
 * the fallback is **not reproduced** - the tag is left out. When a logo appears, the fallback is
 * one line in {@see self::tags()}.
 */
final class SocialCard
{
    public const SITE_NAME = 'Mandrivnyk';

    /** Language => Open Graph locale. Production: `uk_UA` / `ru_RU`. */
    private const OG_LOCALES = ['uk' => 'uk_UA', 'ru' => 'ru_RU'];

    /** Widest derivative used for a card; production asks for 750 wide. */
    private const IMAGE_WIDTH = 800;

    /**
     * @param  string|null  $kind  `home`, `category`, `product`, or null for a page with only the always-printed tags
     * @param  array<string, string>|null  $alternates  the page's hreflang set (language => address), null when it prints none
     * @param  string|null  $image  absolute address of the picture, or null
     * @return list<array{0: string, 1: string, 2: string}> [attribute (`property`|`name`), key, value], never an empty value
     */
    public static function tags(?string $kind, string $title, ?string $description, ?string $canonical, ?array $alternates, ?string $image): array
    {
        // The 404 page is outside the language prefixes and has no language of its own (app locale `en`):
        // it takes the default one, as a bare address does.
        $locale = array_key_exists(app()->getLocale(), (array) config('sites.locales')) ? app()->getLocale() : (string) config('sites.default_locale');
        $others = array_values(array_filter(
            array_keys($alternates ?? (array) config('sites.locales')),
            static fn (string $code) => $code !== 'x-default' && $code !== $locale,
        ));

        $tags = [];
        $add = static function (string $attribute, string $key, ?string $value) use (&$tags): void {
            if ($value !== null && trim($value) !== '') {
                $tags[] = [$attribute, $key, $value];
            }
        };

        $shared = in_array($kind, ['home', 'category', 'product'], true);

        if ($shared) {
            $add('property', 'og:title', $title);
            $add('property', 'og:description', $description);
            if ($kind !== 'category') {
                $add('property', 'og:url', $canonical);
            }
        }
        $add('property', 'og:locale', self::OG_LOCALES[$locale] ?? null);
        $add('property', 'og:site_name', self::SITE_NAME);
        foreach ($others as $other) {
            $add('property', 'og:locale:alternate', self::OG_LOCALES[$other] ?? null);
        }
        if ($kind === 'home' || $kind === 'product') {
            $add('property', 'og:type', 'website');
        }
        if ($shared) {
            $add('property', 'og:image', $image);
        }
        $add('name', 'twitter:card', 'summary_large_image');
        $add('name', 'twitter:title', $title);
        $add('name', 'twitter:description', $description);
        $add('name', 'twitter:image', $image);

        return $tags;
    }

    /**
     * Absolute address of a card-sized JPEG of a stored picture (`CatalogueImage` or
     * `CatalogueCategoryImage`): the widest derivative not over {@see self::IMAGE_WIDTH}, else the
     * narrowest one there is, else the original.
     */
    public static function imageUrl(?object $image, string $root): ?string
    {
        if ($image === null || ($image->path ?? '') === '') {
            return null;
        }

        $derivatives = app(ImageDerivativeService::class);
        $widths = $derivatives->applicableWidths($image->width);
        $fitting = array_filter($widths, static fn (int $width) => $width <= self::IMAGE_WIDTH);
        $width = $fitting !== [] ? max($fitting) : min($widths);

        $url = Storage::disk('public')->url($derivatives->derivativePath($image->path, $width, 'jpeg'));

        return preg_match('~^https?://~', $url) === 1 ? $url : rtrim($root, '/').'/'.ltrim($url, '/');
    }
}
