<?php

namespace App\Modules\Sites\Catalogue;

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
 * **Deposit.** Legacy prints `{$p.price}`, i.e. `shop_product.price`. That column is Webasyst's price
 * of the product's *default* SKU (`shop_product.sku_id`); ours is the product's **main variant**
 * (P-34/P-76), not {@see CatalogueProduct::price()} (ADR 0023: the used variant first). Measured
 * 2026-10-17 against the legacy dump: the main variant's price equals `shop_product.price` for 188 of
 * the 190 migrated products, `price()` for 109. It is the *card's* number as legacy shows it, not the
 * deposit rule of the order ({@see \App\Modules\Rental\Deposit\ProductDeposit}).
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
            'deposit' => self::whole($product->mainVariant()?->price),
            'used' => self::whole($product->usedPrice),
        ];
    }

    private static function whole(mixed $price): ?int
    {
        return $price !== null && (float) $price > 0 ? (int) round((float) $price) : null;
    }
}
