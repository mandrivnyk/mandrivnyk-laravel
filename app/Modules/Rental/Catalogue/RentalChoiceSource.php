<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;

/**
 * P-518 (owner's decision 28.10), P-538: WHERE the list a renter chooses from comes from - the park or the catalogue grid.
 *
 * THE PREDICATE, one for the storefront and the admin: a product is read from the park when it has at least one
 * unit that is not written off and NAMES ITS VARIANT - by a variant that itself has a name (P-556) (P-538; before it the predicate stood on a non-blank `size`).
 * Why the size could not hold it, measured on dev 2026-10-28: of the 78 products whose variants really differ, 3
 * differ by size alone and 36 by colour alone, and `fleet_units` has no colour to write - so 36 parks would have had
 * to put a colour in a field called size. Otherwise the product stays on the grid.
 *
 * Why this and not "has any unit": a park that holds units but names no variant says nothing about what they are,
 * and inventing it from the catalogue is forbidden. Why "not written off": a written-off unit is out of the park,
 * so it can neither switch a product over nor be offered.
 *
 * P-570: the storefront's choice is this park and nothing else - not the grid, not what is for sale. The constant
 * and the predicate stay for the admin, which still tells a park product from one that has no park yet.
 */
class RentalChoiceSource
{
    public const PARK = 'park';

    public const GRID = 'grid';

    public static function of(CatalogueProduct $product): string
    {
        $product->loadMissing('fleetUnits.variant.translations');

        foreach ($product->fleetUnits as $unit) {
            if ($unit->status !== FleetUnitStatus::WrittenOff && $unit->variant !== null && self::isNamed($unit->variant)) {
                return self::PARK;
            }
        }

        return self::GRID;
    }

    /**
     * P-556: a variant that can be told to a visitor - the catalogue's own label exists in at least one language. A
     * unit that points at a variant with no label in either is no answer to "which variant is it": it neither
     * switches the product to the park nor is offered. Deliberately the weakest test that still says "named": a
     * variant named in one language only keeps the park as before (what the other language shows is P-547's gap, said
     * on the screen). Nothing is invented; the person names the variant on the product card.
     */
    public static function isNamed(CatalogueProductVariant $variant): bool
    {
        $variant->loadMissing('translations');

        foreach (['uk', 'ru'] as $locale) {
            $label = VariantsBlockPresenter::variantColumnLabel($variant, $locale);
            if ($label !== null && trim($label) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The variants the park can hand over now: `ready` units only, equal variants one entry. The label is the
     * catalogue's own ({@see VariantsBlockPresenter::variantColumnLabel()}) - never assembled here; a variant with no
     * label cannot be told apart by a visitor and is not offered. Two variants that read the same are one entry.
     *
     * @return list<array{id: int, label: string}> in the order of the catalogue's variants
     */
    public static function variants(CatalogueProduct $product, string $locale): array
    {
        $product->loadMissing('fleetUnits.variant.translations');

        $byId = [];
        foreach ($product->fleetUnits as $unit) {
            /** @var FleetUnit $unit */
            if ($unit->status !== FleetUnitStatus::Ready || $unit->variant === null) {
                continue;
            }
            $byId[(int) $unit->variant->id] ??= $unit->variant;
        }
        uasort($byId, fn ($a, $b): int => [$a->sort, $a->id] <=> [$b->sort, $b->id]);

        $byLabel = [];
        foreach ($byId as $id => $variant) {
            $label = VariantsBlockPresenter::variantColumnLabel($variant, $locale);
            if ($label === null || trim($label) === '' || isset($byLabel[$label])) {
                continue;
            }
            $byLabel[$label] = ['id' => $id, 'label' => $label];
        }

        return array_values($byLabel);
    }

    /** The short word for a list column. */
    public static function word(CatalogueProduct $product): string
    {
        return self::of($product) === self::PARK ? 'Парк' : 'Не парк';
    }

    /**
     * P-539: the three states a list of products tells apart. `$units` is the number of the product's units that are
     * not written off (the same units {@see self::of()} looks at), counted by the query, never here.
     */
    public static function listWord(CatalogueProduct $product, int $units): string
    {
        return match (true) {
            self::of($product) === self::PARK => 'Парк',
            $units > 0 => 'Варіант не названо',
            default => 'Парку немає',
        };
    }

    /**
     * P-518, P-570: what the admin says about a product. Since P-570 the storefront's rental choice is the PARK and
     * nothing else - neither the catalogue grid nor what is for sale. The new variants on offer are printed in the
     * buying list of the product page, a different block; this sentence says so, because a first reading of P-570 did
     * put them in the choice and the admin promised it for a while after that was taken back.
     */
    public static function sentence(CatalogueProduct $product): string
    {
        $notForRent = ' '.__('Нові варіанти на продаж у вибір оренди не йдуть — вони лише в блоці «Що купити» на сторінці товару.')
            .' '.__('Каталожна сітка в перелік не йде.');
        if (self::of($product) === self::GRID) {
            return __('Перелік на вітрині не з парку: у парку немає жодної одиниці, що називає свій варіант, тому вибору на вітрині немає зовсім. Щойно така одиниця зʼявиться, перелік піде з парку.')
                .$notForRent;
        }
        $labels = array_column(self::variants($product, 'uk'), 'label');

        return match (true) {
            count($labels) > 1 => __('Перелік на вітрині береться з парку: :labels (одиниці в стані «готово»).', ['labels' => implode('; ', $labels)]).$notForRent,
            count($labels) === 1 => __('Перелік береться з парку, але готовий до видачі лише один варіант (:label): на вітрині він показаний уже вибраним, без вибору.', ['label' => $labels[0]]).$notForRent,
            default => __('Перелік береться з парку, але жодної одиниці з варіантом у стані «готово» немає: вибору на вітрині немає.').$notForRent,
        };
    }
}
