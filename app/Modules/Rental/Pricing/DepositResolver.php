<?php

namespace App\Modules\Rental\Pricing;

/**
 * Ported from `shopProkatProductPolicy::depositPrice()`
 * (../legacy/prokat/wa-apps/shop/plugins/prokat/lib/classes/shopProkatProductPolicy.class.php:32-36).
 *
 * Deviation from legacy — ADR 0014, deviation 2: legacy treats a stored
 * `deposit_price` of `0` as "no manual override, fall back to the default
 * price", making an explicit zero deposit impossible. Here `null` means
 * "inherit the fallback price" and `0.0` means a real, literal zero deposit.
 * Callers own the null-vs-zero decision (e.g. reading an unset DB column as
 * null instead of legacy's `0`); this class no longer treats zero as a
 * sentinel.
 */
final class DepositResolver
{
    /**
     * @param  ?float  $deposit  explicit deposit override, or null to inherit `$fallbackPrice`
     * @param  float  $fallbackPrice  price to fall back to when no override is set
     */
    public function resolve(?float $deposit, float $fallbackPrice): float
    {
        if ($deposit !== null) {
            return $this->money($deposit);
        }

        return $this->money($fallbackPrice);
    }

    /**
     * Ported from `shopProkatProductPolicy::money()` — rounds to 2 decimal
     * places and clamps negatives to zero, unlike `PriceCalculator::money()`
     * which rounds to 4 and never clamps.
     */
    private function money(float $value): float
    {
        return round(max(0.0, $value), 2);
    }
}
