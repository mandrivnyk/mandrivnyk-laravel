<?php

namespace App\Modules\Sites\Support;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use Illuminate\Support\Facades\Storage;

/**
 * P-337: the `og:` and `twitter:` tags of a storefront page - the card a messenger unfolds when
 * a link is shared. Source of truth: the production theme (ADR 0034),
 * `wa-data/public/shop/themes/supreme/head.html:71-102` and `:166-190`, and, for a product, the
 * Webasyst core (`shopFrontendProduct::getMetafields`, below). The size snapshot of 2026-09-22
 * does not record these tags; the one of 2026-10-24 (`...-2026-10-24-p445.json`, P-445) does, and
 * `php artisan sites:snapshot:content` measures this class against it.
 *
 * **What production prints, by page type.**
 * - everywhere: `og:locale`, `og:site_name` (`Mandrivnyk`), `og:locale:alternate`, and the four
 *   `twitter:` tags - `card` (`summary_large_image`), `title`, `description`, `image`;
 * - the home page only (`$action == 'default'`): `og:title`, `og:description`, `og:url`,
 *   `og:image`, `og:type` (`website`);
 * - a category: `og:title`, `og:description`, `og:image` (banner, then `params.img`, then logo);
 * - **a product page: the five `og:` tags too, and `product:price:*`.** The THEME prints none of them (its
 *   `head.html` has no branch for a product), which is what the first reading of 2026-10-18 saw, and it concluded
 *   from that that the page has no card. It has: the Webasyst CORE adds `og:type`, `og:title`, `og:description`,
 *   `og:image`, `og:url`, `product:price:amount`, `product:price:currency` and, when the product has a video,
 *   `og:video` to the page (`shopFrontendProduct::getMetafields`, and `:253`). The snapshot of 2026-10-24 proves
 *   it: the five are on **302 of 302** product pages (`product:price:amount` on 300, `og:video` on 82). The earlier
 *   statement that production prints "none of the five" on a product was false, and so was the "deliberate departure"
 *   (owner, 2026-10-18) that stood on it: the owner took the production rule on 2026-10-24 (P-448).
 *
 * **The product card follows production (P-448).**
 * - `og:title` is the name of the THING, not the page's `<title>`: production prints the product's own `meta_title`
 *   (legacy has 4 ru and 5 uk ones) and, where it is blank, the product's name. We keep that name apart
 *   from the rental name of the page ({@see \App\Modules\Rental\Models\CatalogueProduct::itemName()}, filled from
 *   `shop_product.name` and, in uk, `mylang` `name`, which is where the two were already apart in legacy) and take the
 *   title by the same order: {@see \App\Modules\Rental\Models\CatalogueProduct::shareTitle()}. **A product without
 *   a plain name** (made by hand, no `legacy_id`: 8 of 198 at 2026-10-24) prints the page's own name - the plain
 *   `name`, without the mask of `<title>` - and never the rental title; that stand-in is ours, production has no such
 *   product. `twitter:title` stays the `<title>`: the theme prints it there, apart from the core. The name is printed
 *   as legacy holds it: 84 of the 484 legacy names say "на прокат" themselves, and production's tag says so too.
 * - `og:type` is `og:product`.
 * - `product:price:amount` is the product's price as the page shows it (ADR 0023: the second-hand variant's, else the
 *   first new one), whole hryvnias, with `product:price:currency` `UAH`. Not printed when the product has no price.
 *   Measured 2026-10-24 on 151 products with a page: 117 equal to production's, 1 has no price on either side;
 *   **33 differ and are known**: production prints the core's raw `shop_product.price`, the price of the product's
 *   MAIN variant, which on these is the new one (302: production 5190, used 3700), while the page - and the owner,
 *   P-448 - speak of the second-hand price. The card says what the page says.
 *   **A deliberate departure, decided by the owner after the measurement (2026-10-24), not a debt: these 66 pages (33
 *   products x 2 languages, `sites:snapshot:content` "product:price:amount differs: product 66") differ from production
 *   for good.** The reason, in his words: the tag advertises what the buyer CAN BUY from the page (P-447), not the price
 *   of a variant that is not on sale. Do not "bring it to production" - that would break P-447.
 * - `og:video` is the product's `video_url`, when it has one: 41 products, the same 41 production prints (82 pages).
 *
 * **Still different from production, named (P-448 did not touch them).** `og:description` of a product: production
 * prints `meta_description`, else the summary, and nothing where both are blank; we print the page's meta description
 * (53 products where production is silent, another text on 243 pages). A category: production prints `og:type` and
 * `og:url`, we do not (110 pages), and its `og:description` is the raw `meta_description`, ours has the mask appended
 * (16). A static page and a landing: production prints the page's name (`<title>` on seven), our `og:title` differs
 * on all 21. The numbers come from `docs/seo/content-parity-2026-10-24.md`.
 *
 * **A blog page keeps its card - the owner's decision, 2026-10-24.** Production prints no `og:` or `twitter:` tag on
 * any of the 16 blog pages (measured), we print seven. Copying that would take the working card off a page whose whole
 * purpose is to be shared (a guide), so the difference stays: it is a loss we refuse, not an oversight.
 *
 * **Values are never invented.** The description is the page's meta description, `og:url` the canonical address,
 * `og:locale` and the alternate come from the same language set that `hreflang` prints ({@see Hreflang}). A tag
 * without a value is not printed.
 *
 * **The picture (P-349).** Production falls back to the theme's `logo.png` for the whole site, but
 * that file is 150x137 px - under the 200x200 floor below which Facebook ignores an image - so it
 * is not ported. The fallback is {@see self::FALLBACK}, a mark of our own (`tools/logo.py`),
 * 1200x630: the proportion `twitter:card = summary_large_image`, which production prints on every
 * page, asks for. `twitter:image` is printed on **every** page (theme line 102 sits outside any
 * `if`), `og:image` on every page that prints the `og:` block.
 *
 * **Departure from production, deliberate (P-349): on a category `twitter:image` is the
 * category's own picture, not the logo.** Production hands the logo to `twitter:image` there.
 * We keep the category picture: it tells a reader more, and search does not read these fields.
 *
 * **A category picture is never shared below 200x200** ({@see self::MIN_SIDE}): the 160 px
 * derivative (`image_104-160.jpg`) is under the floor and the tag would do nothing, so the
 * original is used when the derivatives are all narrower than the floor.
 */
final class SocialCard
{
    public const SITE_NAME = 'Mandrivnyk';

    /** Production: `$config->getCurrency(false)`. */
    private const CURRENCY = 'UAH';

    /** Language => Open Graph locale. Production: `uk_UA` / `ru_RU`. */
    private const OG_LOCALES = ['uk' => 'uk_UA', 'ru' => 'ru_RU'];

    /** Widest derivative used for a card; production asks for 750 wide. */
    private const IMAGE_WIDTH = 800;

    /** Smallest side Facebook accepts for `og:image`. */
    public const MIN_SIDE = 200;

    /** The picture of a page that has none of its own. */
    public const FALLBACK = '/images/social-card.png';

    /**
     * @param  string|null  $kind  `home`, `category`, `product`, or null for a page with only the always-printed tags
     * @param  array<string, string>|null  $alternates  the page's hreflang set (language => address), null when it prints none
     * @param  string|null  $image  absolute address of the picture, or null
     * @param  array{title?: ?string, price?: ?string, video?: ?string}|null  $product  P-448: what only a product page adds - `title` (the name of the thing, for `og:title`), `price` (whole hryvnias, already formatted) and `video`
     * @return list<array{0: string, 1: string, 2: string}> [attribute (`property`|`name`), key, value], never an empty value
     */
    public static function tags(?string $kind, string $title, ?string $description, ?string $canonical, ?array $alternates, ?string $image, ?array $product = null): array
    {
        // The 404 page is outside the language prefixes and has no language of its own (app locale `en`):
        // it takes the default one, as a bare address does.
        $locale = array_key_exists(app()->getLocale(), (array) config('sites.locales')) ? app()->getLocale() : (string) config('sites.default_locale');
        $others = array_values(array_filter(
            array_keys($alternates ?? (array) config('sites.locales')),
            static fn (string $code) => $code !== 'x-default' && $code !== $locale,
        ));

        $image ??= rtrim(request()->getSchemeAndHttpHost(), '/').self::FALLBACK;

        $tags = [];
        $add = static function (string $attribute, string $key, ?string $value) use (&$tags): void {
            if ($value !== null && trim($value) !== '') {
                $tags[] = [$attribute, $key, $value];
            }
        };

        $shared = in_array($kind, ['home', 'category', 'product'], true);

        if ($shared) {
            $add('property', 'og:title', $kind === 'product' ? ($product['title'] ?? $title) : $title);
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
            $add('property', 'og:type', $kind === 'product' ? 'og:product' : 'website');
        }
        if ($shared) {
            $add('property', 'og:image', $image);
        }
        if ($kind === 'product') {
            $add('property', 'product:price:amount', $product['price'] ?? null);
            $add('property', 'product:price:currency', ($product['price'] ?? null) === null ? null : self::CURRENCY);
            $add('property', 'og:video', $product['video'] ?? null);
        }
        $add('name', 'twitter:card', 'summary_large_image');
        $add('name', 'twitter:title', $title);
        $add('name', 'twitter:description', $description);
        $add('name', 'twitter:image', $image);

        return $tags;
    }

    /** A price for `product:price:amount`: whole hryvnias (no kopecks on screen, owner 2026-10-02); null for none or zero. */
    public static function amount(mixed $price): ?string
    {
        if ($price === null || ! is_numeric($price) || (float) $price <= 0) {
            return null;
        }

        return (string) (int) round((float) $price);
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

        $path = $derivatives->derivativePath($image->path, $width, 'jpeg');
        if ($image instanceof CatalogueCategoryImage && $width < self::MIN_SIDE && ($image->width ?? 0) >= self::MIN_SIDE) {
            $path = $image->path;
        }

        $url = Storage::disk('public')->url($path);

        return preg_match('~^https?://~', $url) === 1 ? $url : rtrim($root, '/').'/'.ltrim($url, '/');
    }
}
