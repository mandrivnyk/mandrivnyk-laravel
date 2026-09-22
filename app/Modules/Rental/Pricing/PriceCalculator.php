<?php

namespace App\Modules\Rental\Pricing;

/**
 * Ported 1:1 from `shopProkatPricing`
 * (../legacy/prokat/wa-apps/shop/plugins/prokat/lib/classes/shopProkatPricing.class.php),
 * except that the weekend rate is read from `Tariff::weekendTierDay()`
 * instead of the hard-coded `price_2` column — ADR 0014, deviation 1.
 *
 * No database, no exceptions: a missing or zero step silently prices at
 * zero, exactly like the legacy class. Callers decide whether a zero price
 * is acceptable.
 */
final class PriceCalculator
{
    /**
     * Ported from `shopProkatPricing::unitPrice()`.
     */
    public function unitPrice(Tariff $tariff, int $days, bool $weekend = false): float
    {
        $days = max(1, $days);

        if ($weekend) {
            return $this->money($tariff->priceForDay($tariff->weekendTierDay()));
        }

        $max = $tariff->maxDay();

        if ($days <= $max) {
            return $this->money($tariff->priceForDay($days));
        }

        return $this->money($tariff->priceForDay($max) + ($days - $max) * $tariff->priceNext());
    }

    /**
     * Ported from `shopProkatPricing::total()`. Rounds twice — once inside
     * `unitPrice()`, once here after multiplying by quantity — exactly as
     * legacy does; kept even though it has no practical effect while source
     * tariffs are integers (see migration/06-pricing-model.md, Q2).
     */
    public function total(Tariff $tariff, int $days, float $quantity = 1.0, bool $weekend = false): float
    {
        return $this->money($this->unitPrice($tariff, $days, $weekend) * max(0.0, $quantity));
    }

    /**
     * Ported from `shopProkatPricing::adjustment()`. Bridges the rental unit
     * price with the SKU's regular retail price so the difference can ride
     * along as a cart-level service line (see
     * migration/06-pricing-model.md, Q6). May be negative.
     */
    public function adjustment(float $rentalUnitPrice, float $skuPrimaryPrice): float
    {
        return $this->money($rentalUnitPrice - $skuPrimaryPrice);
    }

    private function money(float $value): float
    {
        return round($value, 4);
    }
}
