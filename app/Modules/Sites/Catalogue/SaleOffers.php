<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Orders\Sale\UsedForSale;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;

/**
 * P-507 (owner's decision of 26.10): the product page lists what can be bought ONCE - used pieces and new
 * variants in one list, under the calculator, with one button. This is the one assembler the card asks for:
 * the rules stay with their owners ({@see UsedForSale} for a used piece, {@see NewForSale} for a new one)
 * and the template decides nothing - it prints a list that already says what is available.
 *
 * Used pieces first, as the old table had them; they are all listed, available or not (unchanged). NEW variants
 * are listed only where {@see NewForSale::offersOf()} offers them (P-570, owner 31.10): the earlier "show everything
 * that could be" no longer holds for them - a new variant with stock 0 is legacy noise, not a thing for sale.
 *
 * Two things are deliberately NOT in the list:
 *
 * - any number of units. Stock is a gate, never a quantity on the page (ADR 0010, P-483).
 * - the price of a new variant that {@see NewForSale::priceIsSane()} holds back: such a variant is no longer
 *   listed at all (P-570), so its price cannot reach the page.
 */
final class SaleOffers
{
    /**
     * @param  string  $locale  the page's language: a variant's name is translated, and the list is printed
     * @return list<array{id: int, name: ?string, state: string, price: ?int, available: bool}>
     */
    public static function of(CatalogueProduct $product, string $locale): array
    {
        $product->loadMissing(['variants.translations']);

        $used = $product->variants->filter(fn (CatalogueProductVariant $v): bool => $v->condition === VariantCondition::Used)->values();
        $new = $product->variants->filter(fn (CatalogueProductVariant $v): bool => $v->condition === VariantCondition::New)->values();

        // One query for what live sale lines hold, and one for what the new variants have already sold.
        $held = UsedForSale::held($used->pluck('id')->map(fn ($id) => (int) $id)->all());
        $offered = NewForSale::offersOf($product)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $rows = [];
        foreach ($used as $variant) {
            $rows[] = [
                'id' => (int) $variant->id,
                'name' => self::label($variant, $locale),
                'state' => VariantCondition::Used->value,
                'price' => $variant->price === null ? null : (int) round((float) $variant->price),
                'available' => UsedForSale::isOffered($variant) && ! in_array((int) $variant->id, $held, true),
            ];
        }
        foreach ($new as $variant) {
            // P-570: a new row is printed only for what NewForSale really offers - every printed row can be bought.
            if (! in_array((int) $variant->id, $offered, true)) {
                continue;
            }
            $rows[] = [
                'id' => (int) $variant->id,
                'name' => self::label($variant, $locale),
                'state' => VariantCondition::New->value,
                'price' => $variant->price !== null ? (int) round((float) $variant->price) : null,
                'available' => true,
            ];
        }

        return $rows;
    }

    /**
     * The name as the row prints it: the state word is the row's MARK, so it does not stand in the name as well -
     * the same reading the table of P-338 used, taken from its presenter rather than written again.
     */
    private static function label(CatalogueProductVariant $variant, string $locale): ?string
    {
        $label = VariantsBlockPresenter::variantColumnLabel($variant, $locale);

        return ($label ?? '') === '' ? NewForSale::variantName($variant, $locale) : $label;
    }

    /** The id the page checks by default: the first row that can actually be bought, or null when none can. */
    public static function firstAvailable(array $rows): ?int
    {
        foreach ($rows as $row) {
            if ($row['available']) {
                return (int) $row['id'];
            }
        }

        return null;
    }
}
