<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Catalogue\RentalChoiceSource;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;

/**
 * P-494: what a renter is choosing between. Until this card the rental line knew no variant at all - the
 * visitor never picked one - and among the skis and the ski bags the variants differ by SIZE, so the
 * request said nothing about which one was wanted.
 *
 * P-570 replaced the source: see {@see self::choices()}. Neither the catalogue grid nor what is for sale
 * is read here any more.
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
     * P-570 (owner's decision 31.10, confirmed the same evening on the live storefront): the choice is the PARK and
     * nothing else - the named variants of the units that are ready to hand over ({@see RentalChoiceSource::variants()}).
     * What is for sale is no rental choice: a first reading of this card let the new-for-sale variants in as a second
     * source, and on a product with an empty park they filled the list with exactly what the owner had complained
     * about. The catalogue grid is no source either. An empty park means an empty choice - 193 of the 198 products on
     * dev as this is written - and it fills up when a person enters the park, never from the catalogue.
     *
     * Everything the park offers comes back - none, one or many - so that the page can tell «nothing to say» from
     * «exactly one, shown as chosen» ({@see self::needsChoice()}). Two variants that read the same are one entry.
     * The label is the catalogue's own ({@see VariantsBlockPresenter::variantColumnLabel()}), never built here.
     *
     * The buying list below the calculator is a different block with a different rule ({@see SaleOffers}): it keeps
     * printing the used pieces and the new variants really for sale. Mixing the two blocks is what went wrong first.
     *
     * @return list<array{id: int, label: string}>
     */
    public static function choices(CatalogueProduct $product, string $locale): array
    {
        // One source, already deduplicated by label there: nothing is added, filtered or reordered on the way out.
        return RentalChoiceSource::variants($product, $locale);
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
