<?php

namespace App\Modules\Sites\Catalogue;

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
    public const DAYS = [1, 2, 7, 14];

    /**
     * Expects `variants` and `tariff.tiers` loaded.
     *
     * @return array{rates: ?array<int, ?int>, deposit: ?int, used: ?int}
     */
    public static function of(CatalogueProduct $product): array
    {
        $rates = null;
        if ($product->tariff !== null) {
            $tiers = $product->tariff->tiers->pluck('price', 'day');
            $rates = [];
            foreach (self::DAYS as $day) {
                $price = (float) ($tiers[$day] ?? 0);
                $rates[$day] = $price > 0 ? (int) round($price) : null;
            }
        }

        return [
            'rates' => $rates,
            'deposit' => self::whole(ProductDeposit::for($product)->unit),
            'used' => self::whole($product->usedPrice),
        ];
    }

    private static function whole(mixed $price): ?int
    {
        return $price !== null && (float) $price > 0 ? (int) round((float) $price) : null;
    }
}
