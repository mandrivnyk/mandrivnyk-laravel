<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * docs/tasks/P-18-variants-block.md, docs/architecture/admin-catalogue.md
 * §15, ADR 0021: read-only grouping of a product's variants for the
 * catalogue product's admin card — б/в first (the one actually rented out
 * and, per ADR 0021, also for sale), then new. Both groups keep
 * `CatalogueProduct::variants()`'s own order (`sort`, then `id`).
 *
 * Issues no queries of its own. The caller (`EditCatalogueProduct::
 * mutateFormDataBeforeFill()`) must eager-load `variants.translations`,
 * `variants.supplierStocks.supplier` and `variants.images`, plus the
 * product's own `images`, on `$product` beforehand — the constant-query-count
 * requirement ("Готово, коли": "кількість запитів не росте з кількістю
 * варіантів і зображень") depends on that, not on anything this class does.
 *
 * `groups()` assigns each variant's `product` relation to the given
 * `$product` in memory (never queried) so that
 * `CatalogueProductVariant::displayImages()` — which reads `$this->product->
 * images` on a miss — does not lazy-load its own parent per row.
 */
class VariantsBlockPresenter
{
    /**
     * P-19 (docs/tasks/P-19-variants-block-polish.md, "Рішення після ревʼю"):
     * how many thumbnails an image cell shows before collapsing the rest
     * into a "ще N" count — product 8's 28 images used to stretch the row to
     * the page's full height. Eight comes from the data, not from the card's
     * "ще 22" example (which an earlier 6 was fitted to): across the 195
     * products that have photos, the median is 4 images, 62% have 6 or
     * fewer, 76% have 8 or fewer, and the most anyone has is 28 (measured on
     * dev 2026-09-26). Eight therefore leaves three quarters of the rows
     * uncut.
     */
    public const THUMBNAIL_LIMIT = 8;

    /**
     * @return array{used: Collection<int, CatalogueProductVariant>, new: Collection<int, CatalogueProductVariant>}
     */
    public static function groups(CatalogueProduct $product): array
    {
        $variants = $product->variants->each(
            fn (CatalogueProductVariant $variant) => $variant->setRelation('product', $product)
        );

        return [
            'used' => $variants
                ->filter(fn (CatalogueProductVariant $variant) => $variant->condition === VariantCondition::Used)
                ->values(),
            'new' => $variants
                ->filter(fn (CatalogueProductVariant $variant) => $variant->condition === VariantCondition::New)
                ->values(),
        ];
    }

    /**
     * The variant's own translated name (ru, falling back to uk — same
     * fallback chain `RentalCatalogue::productDisplayName()` uses for
     * products), or `null` when neither locale has a row. Not required by
     * the card's own column list, but the card's "Навіщо" section is
     * explicit that the manager needs "ціна, колір, розмір" of the new
     * variant, and colour/size is exactly what this translated name
     * carries (ADR 0021's "Колір: (хакі), Стан: новий" example) — see the
     * port report for this being called out as a gap in the column list.
     */
    public static function displayName(CatalogueProductVariant $variant): ?string
    {
        return $variant->translations->firstWhere('locale', 'ru')?->name
            ?? $variant->translations->firstWhere('locale', 'uk')?->name;
    }

    /**
     * P-19: the "Варіант" column shows the variant's own name only when it
     * adds something beyond the state already said by the group heading
     * ("Б/в" / "Нові") — the card's example is product 8's "Б/У" in the
     * "Б/в — здається в прокат" group. `null` here means the caller must
     * render a dash, same as every other empty cell in this table.
     *
     * "Adds nothing" is decided by stripping known state words/labels
     * (state-only synonyms in both ru and uk, plus the "состояние"/"стан"
     * label) and all punctuation, then checking whether anything is left.
     * The card measured 126 of 664 variants this way (534 with something
     * left) but names no algorithm; this one does not reproduce that exact
     * split (160/504 on the same dev data as of 2026-09-26) — see the port
     * report.
     */
    public static function variantColumnLabel(CatalogueProductVariant $variant): ?string
    {
        $name = self::displayName($variant);

        if ($name === null || trim($name) === '') {
            return null;
        }

        return self::nameAddsInformation($name) ? $name : null;
    }

    private static function nameAddsInformation(string $name): bool
    {
        $normalized = mb_strtolower(trim($name));
        // The "состояние"/"стан" label itself carries no information beyond
        // the group heading — strip it before anything else.
        $normalized = preg_replace('/(состояние|стан)\s*:?\s*/u', '', $normalized) ?? $normalized;
        // "New" state, both locales and their inflections.
        $normalized = preg_replace(
            '/\b(новый|новая|новые|новое|новий|нова|нові|вживаний|вживана|вживані)\b/u',
            '',
            $normalized
        ) ?? $normalized;
        // "Used" state: б/у, б/в, б.у., бу — punctuation between the two
        // letters varies in the legacy data.
        $normalized = preg_replace('/\bб[\s.\/-]{0,2}[ву]\b/u', '', $normalized) ?? $normalized;
        // Whatever punctuation is left (separators between the words just
        // removed) carries nothing on its own.
        $normalized = preg_replace('/[\s,;:.\-\/!()]+/u', '', $normalized) ?? $normalized;

        return $normalized !== '';
    }

    /**
     * "назва товару й варіанта" (rental-schema.md, "Зображення товарів і
     * варіантів") for the thumbnail `alt` in this admin block — never the
     * file name (P-19's finding: `original_filename` leaked into `alt`,
     * visible as underscored legacy file names for images whose Cyrillic
     * name legacy had already mangled). Same ru-then-uk fallback as
     * `RentalCatalogue::productDisplayName()`; falls back to the raw
     * variant name (not `variantColumnLabel()`) because a duplicate-of-state
     * name is still useful in `alt` even when the table column hides it.
     */
    public static function productDisplayName(CatalogueProduct $product): string
    {
        return $product->translations->firstWhere('locale', 'ru')?->name
            ?? $product->translations->firstWhere('locale', 'uk')?->name
            ?? "#{$product->id}";
    }

    public static function imageAlt(CatalogueProduct $product, CatalogueProductVariant $variant): string
    {
        $productName = self::productDisplayName($product);
        $variantName = self::displayName($variant);

        return ($variantName === null || trim($variantName) === '')
            ? $productName
            : "{$productName}, {$variantName}";
    }

    /**
     * What one thumbnail's `<img>` needs: the narrowest derivative that fits
     * the image, with the `width`/`height` of that same file (P-19: the
     * thumbnail used to pull the full original — 248 KB against 37.6 MB
     * across product 8's 28 images).
     *
     * Falls back to the original file when the derivative is not on disk
     * (P-19, "Рішення після ревʼю" point 3). The earlier reading — a missing
     * derivative is the reconciler's problem, not this screen's — was right
     * about whose problem it is and wrong about who should see it:
     * `ImageReconciler` asks whether derivatives exist in *some* width,
     * this screen asks for the *narrowest* one, and a broken thumbnail fell
     * through that gap while the reconciliation stayed green. E-10 closes
     * the gap from the reconciler's side; here the manager sees the photo,
     * heavy but present, instead of a broken image.
     *
     * @return array{src: string, width: ?int, height: ?int}
     */
    public static function thumbnail(CatalogueImage $image): array
    {
        $disk = Storage::disk('public');
        $width = self::thumbnailWidth($image);

        if ($width !== null) {
            $path = (new ImageDerivativeService)->derivativePath($image->path, $width, 'jpeg');

            if ($disk->exists($path)) {
                return [
                    'src' => $disk->url($path),
                    'width' => $width,
                    'height' => self::thumbnailHeight($image),
                ];
            }
        }

        return [
            'src' => $disk->url($image->path),
            'width' => $image->width,
            'height' => $image->height,
        ];
    }

    /**
     * `null` only for the legacy rows `rental-schema.md` says are not
     * backfilled with a width — measured 0 of 1220 on dev 2026-09-26, but
     * the column is nullable, so this does not assume it never happens.
     */
    private static function thumbnailWidth(CatalogueImage $image): ?int
    {
        if ($image->width === null) {
            return null;
        }

        return (new ImageDerivativeService)->applicableWidths($image->width)[0];
    }

    /**
     * Proportional to `thumbnailWidth()`, same rounding as
     * `ImageDerivativeService::resize()` — this does not open the derivative
     * file to measure it, it trusts the same ratio the generator used.
     */
    private static function thumbnailHeight(CatalogueImage $image): ?int
    {
        $width = self::thumbnailWidth($image);

        if ($width === null || $image->height === null) {
            return null;
        }

        return (int) round($image->height * ($width / $image->width));
    }
}
