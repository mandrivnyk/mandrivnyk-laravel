<?php

namespace App\Modules\Sites\Catalogue;

/**
 * P-389: the purchase offer of the product page - "perhaps buying is cheaper". Ports legacy's
 * `shopProkatPurchaseOfferPolicy::shouldShow()` (lib/classes/shopProkatPurchaseOfferPolicy.class.php:28)
 * as production runs it (`purchase_offer_enabled` 1, `purchase_offer_threshold` 70, measured by P-385):
 *
 *     show  <=>  used > 0  and  rental >= used x 70 / 100
 *
 * `rental` is the price of the chosen period times the quantity and nothing else: legacy's browser
 * script compares `state.total` (`rate * qty`, js/prokat-v2.js:440-441) with `usedPrice * qty`, and the
 * deposit is not in either number. The threshold is inclusive (`>=`). The words say "has matched the
 * price", the rule says seventy per cent; the words travel as they are and the threshold is not
 * adjusted to them. Both sides are the whole hryvnias the page prints (owner's rule of 2026-10-02),
 * compared in integers: `rental x 100 >= used x quantity x 70`.
 *
 * The used price is {@see CardPrices}' `used`; it is not computed here. No used price, no offer.
 * Nothing here reads stock or bookings (ADR 0010).
 */
final class PurchaseOffer
{
    public const THRESHOLD_PERCENT = 70;

    public static function applies(int $rentalTotal, ?int $usedPrice, int $quantity): bool
    {
        if ($usedPrice === null || $usedPrice <= 0 || $quantity < 1) {
            return false;
        }

        return $rentalTotal * 100 >= $usedPrice * $quantity * self::THRESHOLD_PERCENT;
    }
}
