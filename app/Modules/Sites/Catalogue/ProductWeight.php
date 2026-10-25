<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueProduct;

/**
 * P-470: the weight a row of a category prints ("Вага: 3,74 кг"). Legacy's `prokat-products.hub-offer.html` printed
 * `shop_prokat.weight`, a free text column nobody carried over (176 of 201 rows non-empty). Here the weight is a
 * characteristic, and the row reads it instead of copying a string.
 *
 * Which characteristic, in this order (dev, measured 2026-10-25, 151 published products):
 *  1. `ves` (124 products) - the weight, a number in kg;
 *  2. `weight` (14) - the same, from the second dictionary;
 *  3. `ves1` (3) - free text ("M: 140 г, L: 170 г"), printed as it is.
 * The fourth, `ves_bez_kolyshkov_i_upakovki_` (11), is NOT taken: it is a different weight (without pegs and
 * packing), and on every one of the 11 products `ves` is there too, so it would never be the only one. A product
 * with none of the three has no weight line at all (10 of 151).
 *
 * Legacy cut a bracket off the text (`regex_replace:'/\s*\(.*$/':''` - "2,01кг (+ 0,21кг Footprint)" prints as
 * "2,01кг"); the same cut is made here on the text. No option of these characteristics has a bracket today, the
 * cut is kept so the rule is the one production has. Expects `attributeValues` loaded with `attribute` and `option`
 * ({@see ProductCards::load()}).
 */
final class ProductWeight
{
    public const CODES = ['ves', 'weight', 'ves1'];

    public static function of(CatalogueProduct $product): ?string
    {
        $own = $product->attributeValues->whereNull('catalogue_product_variant_id');

        foreach (self::CODES as $code) {
            $value = $own->first(fn (CatalogueAttributeValue $v) => $v->attribute->code === $code && $v->option !== null);
            if ($value === null) {
                continue;
            }

            $text = self::text($value);
            if ($text !== null) {
                return $text;
            }
        }

        return null;
    }

    private static function text(CatalogueAttributeValue $value): ?string
    {
        $option = $value->option;
        $kg = $option->value_numeric;

        if ($kg !== null && $value->attribute->unit === 'kg') {
            if ($kg <= 0) {
                return null;
            }

            return rtrim(rtrim(number_format($kg, 3, ',', ''), '0'), ',').' '.__('sites.card.kg');
        }

        $text = trim((string) preg_replace('/\s*\(.*$/u', '', (string) $option->value));

        return $text === '' ? null : $text;
    }
}
