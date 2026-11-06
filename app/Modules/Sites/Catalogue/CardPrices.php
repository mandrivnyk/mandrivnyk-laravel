<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Rental\Deposit\ProductDeposit;
use App\Modules\Rental\Models\CatalogueProduct;

/**
 * P-327: the money block of a product card in a category list. Ports the top of legacy's
 * `prokat-products.grid.html`: four daily rates, the deposit, the used price.
 *
 * **Rates.** `prokat_price_1/2/7/14`, here the tariff's tiers of day 1, 2, 7 and 14. A day without a
 * tier is `null` and prints a dash (legacy printed `0`; as in {@see RentalPriceTable}, the choice
 * cannot be seen in the data: every tariff holds all four days, measured 2026-10-17). A product
 * without a tariff has no rates at all - the whole block is `null`. The weekend stays a fixed label,
 * `weekend_mode` is empty in all 187 tariffs (P-307).
 *
 * **Deposit (P-464).** The deposit of ONE unit as the shop asks it: {@see ProductDeposit} - the
 * product's own value, else the price of the used variant, else the price of the new one. This is
 * legacy's `depositPrice($tariff, $used_price > 0 ? $used_price : <product price>)`, which all six of
 * its callers (product page, calculator, price table, cart, add-to-cart, diagnostics) use. Only the
 * theme's grid template (`prokat-products.grid.html:23`) printed the bare `{$p.price}` (the price of
 * the default SKU, i.e. our main variant); P-327 ported that and so asked for the NEW variant's price
 * on every card, 79 products too much or too little against what the order stores. One source now:
 * the card, the page, the calculator, the cart and the order all read the same number. Prices are
 * not touched, only which one is taken.
 *
 * **Used.** Legacy prints the same `{$p.price}` under "Buy second hand". Here it is the used variant's
 * own price ({@see CatalogueProduct::usedPrice()}), shown only when there is one: the label has to
 * tell the truth. Whole hryvnias, zero is "no number". Nothing here reads stock or bookings (ADR 0010).
 */
final class CardPrices
{
    /**
     * What `rates` holds: the three tiers the storefront shows plus day 1, which stays in the data because
     * {@see CategorySeo} reads `rates[1]` ("from N UAH", the count of models) and `rates[2]` (the weekend minimum).
     * Nobody prints day 1 any more, and nobody iterates `rates` blindly: the tile and the row each name their three.
     */
    public const DAYS = [1, 2, 5, 10];

    /**
     * P-474: the three tiers a person is shown, on the tile AND on the row of a category list; both views ask for
     * them by name through `shown`.
     *
     * DEPARTURE FROM LEGACY, on purpose - the owner's decision of 2026-10-25, for both views. Production's tile
     * prints four lines (1 day, 2*, 7, 14) and its row (`hub-offer.html`, ported 1:1 by P-470) 1 day / weekend /
     * 7 days. The owner asked for 2, 5 and 10 days in both. Do not "fix" this back to production: the difference
     * from the live site is the point. Labels differ by design: the narrow tile (14 on the home page) says
     * "za 2*" (the star carries the weekend note), "za 5", "za 10"; the row says "za 2 dni (Weekend)", "za 5 dniv",
     * "za 10 dniv". Prices are not touched, only which tiers are taken.
     */
    public const SHOWN_DAYS = [2, 5, 10];

    /**
     * Expects `variants` and `tariff.tiers` loaded.
     *
     * @return array{rates: ?array<int, ?int>, shown: ?array<int, ?int>, deposit: ?int, used: ?int, sale: ?int}
     */
    public static function of(CatalogueProduct $product): array
    {
        $rates = null;
        $shown = null;
        if ($product->tariff !== null) {
            $tiers = $product->tariff->tiers->pluck('price', 'day');
            $rates = self::pick($tiers, self::DAYS);
            $shown = self::pick($tiers, self::SHOWN_DAYS);
        }

        // P-478: a thing that is not let out for rent asks no deposit - ProductDeposit hands back the price of the thing when it has no
        // value of its own, and printing that as a "deposit" is the defect. `is_rentable` is the one marker (it agrees with "has a tariff"
        // on all 151 published products, measured 2026-10-25). Such a thing shows `sale` instead: the price of the MAIN variant, the one
        // legacy's `{$p.price}` takes (not the cheapest, not the first: 220 g has two variants, 129 and 511). A rentable thing has no `sale`.
        $rentable = (bool) $product->is_rentable;

        return [
            'rates' => $rates,
            'shown' => $shown,
            'deposit' => $rentable ? self::whole(ProductDeposit::for($product)->unit) : null,
            'used' => self::whole($product->usedPrice),
            'sale' => $rentable ? null : self::whole($product->mainVariant()?->price),
        ];
    }

    /**
     * @param  iterable<int, mixed>  $tiers  price by day
     * @param  list<int>  $days
     * @return array<int, ?int>
     */
    private static function pick($tiers, array $days): array
    {
        $out = [];
        foreach ($days as $day) {
            $price = (float) ($tiers[$day] ?? 0);
            $out[$day] = $price > 0 ? (int) round($price) : null;
        }

        return $out;
    }

    /**
     * Whole hryvnias, and zero is «no number». Public since P-629: {@see HomePage} asks the same question of
     * the price of a new variant it reads from {@see NewForSale}, and a second
     * rounding of money in a second place is exactly what this class exists to prevent.
     */
    public static function whole(mixed $price): ?int
    {
        return $price !== null && (float) $price > 0 ? (int) round((float) $price) : null;
    }
}
