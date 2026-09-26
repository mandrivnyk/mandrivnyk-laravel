<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Support\Collection;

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
}
