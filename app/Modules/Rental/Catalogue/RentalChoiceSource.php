<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;

/**
 * P-518 (owner's decision 28.10): WHERE the list a renter chooses from comes from - the park or the catalogue grid.
 *
 * THE PREDICATE, one for the storefront and the admin: a product is read from the park when it has at least one
 * unit that is not written off and has a non-blank `size`. Otherwise it stays on the grid, as before.
 *
 * Why this and not "has any unit": a park that holds units but knows no sizes (39 of the 40 products with units on
 * dev, 28.10) says nothing about sizes, and inventing them from the catalogue is forbidden. Why "not written off":
 * a written-off unit is out of the park, so it can neither switch a product over nor be offered.
 *
 * Inside a product read from the park there is NO way back to the grid: it offers {@see self::sizes()} or nothing.
 */
class RentalChoiceSource
{
    public const PARK = 'park';

    public const GRID = 'grid';

    public static function of(CatalogueProduct $product): string
    {
        $product->loadMissing('fleetUnits');

        foreach ($product->fleetUnits as $unit) {
            if ($unit->status !== FleetUnitStatus::WrittenOff && self::normalize($unit->size) !== null) {
                return self::PARK;
            }
        }

        return self::GRID;
    }

    /**
     * The sizes the park can hand over now: `ready` units only, equal sizes one entry, in natural order.
     *
     * @return list<string>
     */
    public static function sizes(CatalogueProduct $product): array
    {
        $product->loadMissing('fleetUnits');

        $bySize = [];
        foreach ($product->fleetUnits as $unit) {
            /** @var FleetUnit $unit */
            if ($unit->status !== FleetUnitStatus::Ready) {
                continue;
            }
            $size = self::normalize($unit->size);
            if ($size !== null) {
                $bySize[mb_strtolower($size)] ??= $size;
            }
        }
        $sizes = array_values($bySize);
        usort($sizes, 'strnatcasecmp');

        return $sizes;
    }

    /** The short word for a list column. */
    public static function word(CatalogueProduct $product): string
    {
        return self::of($product) === self::PARK ? 'Парк' : 'Сітка';
    }

    /** P-518: what the admin says about a product, so that the two behaviours can be told apart on the screen. */
    public static function sentence(CatalogueProduct $product): string
    {
        if (self::of($product) === self::GRID) {
            return 'Перелік розмірів на вітрині береться з каталожної сітки: у парку немає жодної одиниці з розміром. '
                .'Щойно в парку зʼявиться одиниця з розміром, перелік піде з парку.';
        }
        $sizes = self::sizes($product);

        return match (true) {
            count($sizes) > 1 => 'Перелік розмірів на вітрині береться з парку: '.implode(', ', $sizes).' (одиниці в стані «готово»). Каталожна сітка не читається.',
            count($sizes) === 1 => 'Перелік береться з парку, але готовий до видачі лише один розмір ('.$sizes[0].'): вибору на вітрині немає. Каталожна сітка не читається.',
            default => 'Перелік береться з парку, але жодної одиниці з розміром у стані «готово» немає: вибору на вітрині немає. Каталожна сітка не читається.',
        };
    }

    /** Trimmed, inner whitespace collapsed; null for nothing. */
    public static function normalize(?string $size): ?string
    {
        if ($size === null) {
            return null;
        }
        $size = trim((string) preg_replace('/\s+/u', ' ', $size));

        return $size === '' ? null : $size;
    }
}
