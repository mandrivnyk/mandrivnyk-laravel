<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Support\LocalizedName;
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
 * `$product` in memory (never queried) so that `imageAlt()` — which reads
 * `$variant->product` to compose the product's own name into the alt text
 * — does not lazy-load its own parent per row.
 *
 * P-20 (docs/tasks/P-20-variants-block-layout.md): the variants table's
 * image cell shows each variant's own `images()` only, never
 * `CatalogueProductVariant::displayImages()`'s fallback to the product's
 * full gallery — that fallback is the storefront's behaviour, and copying
 * it into every row here is what made the product's photos repeat once per
 * variant. The product's gallery is rendered exactly once, by the
 * "Зображення" section (`filament.rental.catalogue.gallery`), reading
 * `$product->images` directly.
 *
 * P-21 (docs/tasks/P-21-image-viewer.md): `viewerImage()`/`viewerImages()`
 * back the click-to-enlarge overlay shared by both places a gallery is
 * shown (`resources/views/filament/rental/catalogue/image-viewer.blade.php`,
 * included from both `gallery.blade.php` and `variants-group.blade.php`).
 * Unlike `thumbnail()`, the overlay shows the **original** file, never a
 * derivative — a derivative is by definition no wider than the original,
 * and for 670 of the 1220 images on dev it is narrower still (measured
 * 2026-09-26), so it is strictly the wrong choice for "full size". Reads
 * only columns already on the eager-loaded `CatalogueImage` models, no
 * queries of its own.
 */
class VariantsBlockPresenter
{
    /**
     * P-22 (docs/tasks/P-22-gallery-full-width.md) introduced
     * `GALLERY_THUMBNAIL_LIMIT` here, sized at 24 so the product's own
     * "Зображення" section stayed one unbroken row for 192 of 195 products
     * measured on dev 2026-09-26. P-25 (docs/tasks/P-25-gallery-all-thumbs.md)
     * removed it again: the owner's call, looking at product 8's 28 photos,
     * was that a second row costs less than a click — thumbnails already
     * wrap, so hiding the overflow behind "ще N" solved a problem the layout
     * no longer has. The gallery section now always shows every image; only
     * `VARIANT_ROW_THUMBNAIL_LIMIT` below still caps anything.
     *
     * P-22 (docs/tasks/P-22-gallery-full-width.md): how many thumbnails a
     * variant row's own image cell shows before collapsing the rest into a
     * "ще N" count. Split off `THUMBNAIL_LIMIT`, which the P-19 docblock this
     * replaces sized against the gallery ("product 8's 28 images"), a case
     * that no longer lives in this column at all (P-20 moved the product's
     * full gallery out of the variant row).
     *
     * The column itself is narrow — about 14% of the "Варіанти" table's
     * width — so the limit stays small: eight, unchanged from before the
     * split. And, measured on dev 2026-09-26: every one of the 16 variants
     * that has its own image set has exactly one image in it, so in
     * practice this column never shows more than a single thumbnail today —
     * the limit is a guard for when sets start being assigned by hand, not
     * a number chosen against current data the way the gallery's old,
     * now-removed, limit was.
     */
    public const VARIANT_ROW_THUMBNAIL_LIMIT = 8;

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
    /**
     * P-306: `$locale` puts that language first for the storefront; `null` keeps ru, then uk.
     */
    public static function displayName(CatalogueProductVariant $variant, ?string $locale = null): ?string
    {
        $order = $locale === 'uk' ? ['uk', 'ru'] : ['ru', 'uk'];

        return $variant->translations->firstWhere('locale', $order[0])?->name
            ?? $variant->translations->firstWhere('locale', $order[1])?->name;
    }

    /**
     * P-19/P-20: the "Варіант" column shows the variant's own name with the
     * state fragment removed, because the group heading ("Б/в" / "Нові")
     * already says the state — the card's examples are product 8's bare
     * "Б/У" in the "Б/в" group (P-19, reduces to nothing, so a dash) and
     * product 8's "Цвет: BIEGE, Состояние: новый" in the "Нові" group
     * (P-20, reduces to "Цвет: BIEGE" — the state is only *part* of the
     * name there, and the rest must stay). `null` here means the caller
     * must render a dash, same as every other empty cell in this table.
     *
     * The state fragment is stripped from the name itself (case-insensitive
     * matching, but the returned text keeps the original's own casing —
     * "BIEGE" must not come back lower-cased), not decided by a normalized
     * copy and then thrown away: P-19's version only ever returned the
     * *whole* raw name or nothing, which is exactly the bug P-20 reports.
     *
     * P-19 measured 126 of 664 variants reducing to nothing (534 with
     * something left) against a cruder version of this stripping that only
     * matched state words at the start of the string; this version's split
     * was 160/504 on the same dev data (2026-09-26) and was accepted as
     * correct in P-19's review — the card's number, not this algorithm, was
     * wrong. See the port report for both cards' numbers.
     */
    public static function variantColumnLabel(CatalogueProductVariant $variant, ?string $locale = null): ?string
    {
        $name = self::displayName($variant, $locale);

        if ($name === null || trim($name) === '') {
            return null;
        }

        $stripped = self::stripStateFragment($name);

        return $stripped !== '' ? $stripped : null;
    }

    /**
     * P-40 (docs/tasks/P-40-variant-labels.md): the one name a variant goes
     * by wherever a person has to *pick* it and the variants table's group
     * headings are not there to help — the "Показувати це фото у
     * варіантів" window and the note under a gallery thumbnail.
     *
     * The table says a variant with five cells: the group heading (state),
     * "Варіант", "Артикул", "Штрихкод", "Ціна". This label carries the same
     * five facts, always in that order, and skips the ones the variant does
     * not have: state (always present, always first — it is the only fact
     * that tells two "Цвет: зеленый" apart, and the table shows it as the
     * heading), name, article, barcode, price. A variant with no name of its
     * own (or whose name reduces to the bare state, see `variantColumnLabel()`)
     * gets the words "без назви" in the name's place rather than a gap.
     *
     * Uniqueness is *not* decided here — it depends on the other variants —
     * see `variantLabels()`. Reads only loaded relations (`translations`).
     */
    public static function variantLabel(CatalogueProductVariant $variant): string
    {
        $facts = [
            $variant->condition === VariantCondition::Used ? __('Б/в') : __('Новий'),
            self::variantColumnLabel($variant) ?? __('без назви'),
        ];

        if ($variant->article !== null && trim($variant->article) !== '') {
            $facts[] = __('арт. :article', ['article' => $variant->article]);
        }

        if ($variant->barcode !== null && trim($variant->barcode) !== '') {
            $facts[] = __('ШК :barcode', ['barcode' => $variant->barcode]);
        }

        // `price` is a decimal string or null. Null is "no price", a fact to
        // skip — never a 0 (the table shows a dash in the same case).
        // Whole hryvnias (CLAUDE.md, owner 2026-10-02): display only, the
        // stored decimal keeps its kopecks.
        if ($variant->price !== null) {
            $facts[] = number_format((float) $variant->price, 0, ',', ' ').' '.__('грн');
        }

        return implode(' · ', $facts);
    }

    /**
     * P-40: labels for a whole product's variants, unique within it. When
     * two variants still read the same after every fact (same state, name,
     * article, barcode and price), `#id` is appended to each of them — the
     * last link of the chain, never the first, and only where it is needed.
     *
     * @param  iterable<int, CatalogueProductVariant>  $variants  all of one product's variants
     * @return array<int, string> variant id => label
     */
    public static function variantLabels(iterable $variants): array
    {
        $labels = [];

        foreach ($variants as $variant) {
            $labels[$variant->id] = self::variantLabel($variant);
        }

        $counts = array_count_values($labels);

        foreach ($labels as $id => $label) {
            if ($counts[$label] > 1) {
                $labels[$id] = "{$label} · #{$id}";
            }
        }

        return $labels;
    }

    private static function stripStateFragment(string $name): string
    {
        // The "состояние"/"стан" label together with the state word right
        // after it (colon optional) is one fragment to remove as a unit —
        // "Состояние: новый" inside "Цвет: BIEGE, Состояние: новый" must not
        // leave a bare, meaningless "Состояние" behind if the word after it
        // does not match one of the known synonyms for some reason.
        $result = preg_replace(
            '/(состояние|стан)\s*:?\s*(новый|новая|новые|новое|новий|нова|нові|вживаний|вживана|вживані|б[\s.\/-]{0,2}[ву])?/iu',
            '',
            $name
        ) ?? $name;
        // A state word can also stand on its own, without the label — the
        // б/в group's bare "Б/У" (P-19), or a ru name like "Хаки, новый"
        // that never mentions "состояние" at all.
        $result = preg_replace(
            '/\b(новый|новая|новые|новое|новий|нова|нові|вживаний|вживана|вживані)\b/iu',
            '',
            $result
        ) ?? $result;
        $result = preg_replace('/\bб[\s.\/-]{0,2}[ву]\b/iu', '', $result) ?? $result;
        // Removing a word from the middle of a name leaves two spaces where
        // it used to be ("Палатка новая Tramp" → "Палатка  Tramp").
        $result = preg_replace('/\s{2,}/u', ' ', $result) ?? $result;

        // Whatever separators are left dangling where the fragment used to
        // be (a leading/trailing comma, colon, dash…) carry nothing on
        // their own once the words they separated are gone. Brackets are
        // deliberately **not** in this list: they belong to the name itself
        // ("Размер XS Цвет 3636 (красный)"), and trimming them mangled 65
        // of the 504 labels on dev (measured 2026-09-26) — including names
        // this stripping never touched at all.
        return trim($result, " \t\n\r\0\x0B,;:./-!");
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
        return LocalizedName::of($product->translations) ?? "#{$product->id}";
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

    /**
     * P-21: one entry of the image viewer's list — the original file (never
     * a derivative, see the class docblock), its actual dimensions, a
     * human-readable file size, and whether `source` is `derivative` (the
     * card's "стримана позначка ... оригінал втрачено", 514 of 1220 on
     * dev). `$alt` is the same string the caller already computed for the
     * thumbnail row (`productDisplayName()` for the gallery section,
     * `imageAlt()` for a variant's row) — not recomputed here, so the
     * viewer's caption never disagrees with the thumbnail it was opened
     * from.
     *
     * `width`/`height`/`sizeLabel` are `null` exactly when the underlying
     * column is (schema: all three nullable) — the template decides what
     * to omit, this method does not paper over a gap with a placeholder.
     *
     * @return array{src: string, alt: string, width: ?int, height: ?int, sizeLabel: ?string, isDerivative: bool}
     */
    public static function viewerImage(CatalogueImage $image, string $alt): array
    {
        return [
            'src' => Storage::disk('public')->url($image->path),
            'alt' => $alt,
            'width' => $image->width,
            'height' => $image->height,
            'sizeLabel' => $image->size !== null ? self::fileSizeLabel($image->size) : null,
            'isDerivative' => $image->source === CatalogueImage::SOURCE_DERIVATIVE,
        ];
    }

    /**
     * The full gallery, in order — not just the visible slice a thumbnail
     * row caps at its own limit. Since P-25 the gallery section has no such
     * limit at all (every image is "visible"); the variant row still does
     * (`VARIANT_ROW_THUMBNAIL_LIMIT`). The viewer's "ще N" entry point and
     * its ←/→ paging both need every image, not only the ones a thumbnail
     * row chose to draw.
     *
     * @param  Collection<int, CatalogueImage>  $images
     * @return array<int, array{src: string, alt: string, width: ?int, height: ?int, sizeLabel: ?string, isDerivative: bool}>
     */
    public static function viewerImages(Collection $images, string $alt): array
    {
        return $images->map(fn (CatalogueImage $image) => self::viewerImage($image, $alt))->values()->all();
    }

    /**
     * A file size in the panel's own language: the interface is uk/ru
     * (CLAUDE.md), and `Number::fileSize()` only ever says "120.6 KB" —
     * English units and an English decimal point in a caption whose every
     * other word is Ukrainian. Binary steps, as everywhere else that counts
     * bytes; whole numbers stay whole ("870 Б", not "870,0 Б").
     */
    private static function fileSizeLabel(int $bytes): string
    {
        $units = [__('Б'), __('КБ'), __('МБ'), __('ГБ')];
        $unit = 0;
        $value = (float) $bytes;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0
            ? (string) (int) round($value)
            : number_format($value, 1, ',', ' ')).' '.$units[$unit];
    }
}
