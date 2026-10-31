<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Rental\Catalogue\RentalChoiceSource;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;

/**
 * P-494: what a renter is choosing between. Until this card the rental line knew no variant at all - the
 * visitor never picked one - and among the skis and the ski bags the variants differ by SIZE, so the
 * request said nothing about which one was wanted.
 *
 * P-570 replaced the source: see {@see self::choices()}. The catalogue grid is no longer read here.
 *
 * The label is NOT built here: {@see VariantsBlockPresenter::variantColumnLabel()} (P-40) already builds
 * «Колір: червоний» and «Розмір: 165 см, Колір: BIEGE», and it is the same code that writes the product
 * page's own table. One assembler, as the card demands.
 *
 * Two variants that read the same are one choice: a visitor cannot tell them apart, so the first of them
 * stands for the label. Which physical piece is handed over is the park's business (ADR 0010), never the
 * storefront's.
 */
class RentalVariants
{
    /**
     * P-570 (owner's decision 31.10): the choice comes from TWO sources and from nothing else - the named variants
     * of the park's ready units ({@see RentalChoiceSource::variants()}) and the new variants that are really for sale
     * ({@see NewForSale::offersOf()}: on offer, stock left after what is sold, a sane price). The catalogue grid is a
     * source nowhere: legacy noise (a new variant with stock 0, or a price held back) is not offered, and stays in the
     * database untouched.
     *
     * Every entry of the sources comes back - none, one or many - so that the page can tell «nothing to say» from
     * «exactly one, shown as chosen» ({@see self::needsChoice()}). Two variants that read the same are one entry.
     * The label is the catalogue's own ({@see VariantsBlockPresenter::variantColumnLabel()}), never built here.
     *
     * @return list<array{id: int, label: string}>
     */
    public static function choices(CatalogueProduct $product, string $locale): array
    {
        $byLabel = [];
        foreach (RentalChoiceSource::variants($product, $locale) as $v) {
            $byLabel[$v['label']] ??= ['id' => $v['id'], 'label' => $v['label']];
        }
        foreach (NewForSale::offersOf($product) as $variant) {
            $label = VariantsBlockPresenter::variantColumnLabel($variant, $locale);
            if ($label === null || trim($label) === '' || isset($byLabel[$label])) {
                continue;
            }
            $byLabel[$label] = ['id' => (int) $variant->id, 'label' => $label];
        }

        return array_values($byLabel);
    }

    /** True where there is something to choose between: two entries or more. One entry is shown as chosen. */
    public static function needsChoice(CatalogueProduct $product, string $locale): bool
    {
        return count(self::choices($product, $locale)) > 1;
    }

    /** The one id among the choices, or null: an id of another product's variant is not a choice here. */
    public static function chosen(CatalogueProduct $product, string $locale, mixed $id): ?int
    {
        if (! is_string($id) && ! is_int($id)) {
            return null;
        }
        $id = (int) $id;
        foreach (self::choices($product, $locale) as $choice) {
            if ($choice['id'] === $id) {
                return $id;
            }
        }

        return null;
    }

    /** The label of a variant already chosen - for the cart and the confirmation, by the same code. */
    public static function label(?int $variantId, string $locale): ?string
    {
        if ($variantId === null) {
            return null;
        }
        $variant = CatalogueProductVariant::query()->with('translations')->find($variantId);

        return $variant === null ? null : VariantsBlockPresenter::variantColumnLabel($variant, $locale);
    }
}
