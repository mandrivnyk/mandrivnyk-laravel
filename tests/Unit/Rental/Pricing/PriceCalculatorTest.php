<?php

namespace Tests\Unit\Rental\Pricing;

use App\Modules\Rental\Pricing\PriceCalculator;
use App\Modules\Rental\Pricing\Tariff;
use PHPUnit\Framework\TestCase;

/**
 * Ported from `shopProkatPricing`
 * (../legacy/prokat/wa-apps/shop/plugins/prokat/lib/classes/shopProkatPricing.class.php),
 * cross-checked against
 * ../legacy/prokat/wa-apps/shop/plugins/prokat/tests/run.php.
 *
 * Legacy-sourced cases carry a `tests/run.php:<line>` reference; cases with
 * no legacy line are invented to cover edge cases the task card lists but
 * the legacy suite does not exercise directly.
 */
class PriceCalculatorTest extends TestCase
{
    private PriceCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new PriceCalculator();
    }

    /**
     * Same fixture as tests/run.php:118-122: price_1..price_14 = day*100,
     * price_next = 60.
     */
    private function standardTariff(int $weekendTierDay = 2): Tariff
    {
        $steps = [];
        for ($day = 1; $day <= 14; $day++) {
            $steps[$day] = $day * 100;
        }

        return new Tariff($steps, tierCount: 14, priceNext: 60, weekendTierDay: $weekendTierDay);
    }

    // -- Rule 1: days = max(1, (int) $days) ---------------------------------

    public function test_one_day_tariff(): void
    {
        // tests/run.php:124
        $this->assertSame(100.0, $this->calculator->unitPrice($this->standardTariff(), 1));
    }

    public function test_zero_days_is_treated_as_one_day(): void
    {
        // Invented: legacy code applies max(1, (int) $days) but run.php has no
        // direct test for zero/negative input.
        $this->assertSame(100.0, $this->calculator->unitPrice($this->standardTariff(), 0));
    }

    public function test_negative_days_is_treated_as_one_day(): void
    {
        // Invented, same rationale as the zero-days case.
        $this->assertSame(100.0, $this->calculator->unitPrice($this->standardTariff(), -5));
    }

    // -- Rule 2/3: steps up to the largest tier, linear beyond it -----------

    public function test_largest_step_tariff(): void
    {
        // tests/run.php:126 ("fourteen day tariff")
        $this->assertSame(1400.0, $this->calculator->unitPrice($this->standardTariff(), 14));
    }

    public function test_days_after_largest_step_use_the_next_day_rate(): void
    {
        // tests/run.php:127 ("days after fourteen use next-day rate")
        $this->assertSame(1520.0, $this->calculator->unitPrice($this->standardTariff(), 16));
    }

    public function test_one_day_past_the_largest_step_is_linear_not_stepped(): void
    {
        // Invented: exercises max+1 specifically (16 above is max+2), still
        // the same linear formula from Q1/Q2 of migration/06-pricing-model.md.
        $this->assertSame(1460.0, $this->calculator->unitPrice($this->standardTariff(), 15));
    }

    // -- Rule 4: missing or zero step silently prices at zero ---------------

    public function test_missing_step_prices_at_zero_without_throwing(): void
    {
        // Invented: day 5 is absent from the steps array entirely, while the
        // largest step (14) is still present, so it stays the tariff's
        // boundary — matches rule 4 of docs/tasks/P-01-pricing-service.md.
        $steps = [1 => 100, 14 => 1400];
        $tariff = new Tariff($steps, tierCount: 14, priceNext: 60);

        $this->assertSame(0.0, $this->calculator->unitPrice($tariff, 5));
    }

    public function test_zero_step_prices_at_zero_without_throwing(): void
    {
        // Invented: day 5 is present but explicitly zero.
        $steps = [1 => 100, 5 => 0, 14 => 1400];
        $tariff = new Tariff($steps, tierCount: 14, priceNext: 60);

        $this->assertSame(0.0, $this->calculator->unitPrice($tariff, 5));
    }

    public function test_tariff_without_any_steps_prices_at_zero(): void
    {
        // Invented: mirrors the real "unfilled tariff" case documented in
        // migration/06-pricing-model.md ("схоже на баг" #2, product 485) —
        // not a bug here, since the calculator never throws either way.
        $tariff = new Tariff([], tierCount: 0);

        $this->assertSame(0.0, $this->calculator->unitPrice($tariff, 5));
        $this->assertSame(0.0, $this->calculator->unitPrice($tariff, 20));
    }

    public function test_sparse_steps_do_not_shift_the_tier_boundary(): void
    {
        // Invented: mirrors the sparse rental_tariff_tiers table
        // (docs/architecture/rental-schema.md) — an unconfigured or
        // zero-price day is never written as a row. The tariff is really
        // configured through day 14 (tierCount), but only days 1 and 5 have
        // a non-zero price stored, so the highest *present* key (5) must not
        // become the boundary.
        $tariff = new Tariff([1 => 100, 5 => 500], tierCount: 14, priceNext: 60);

        // Day 10 is inside the real range (<=14) with no stored price ->
        // silently zero (rule 4), not a price_next extrapolation off day 5
        // (which would wrongly give 500 + 5*60 = 800).
        $this->assertSame(0.0, $this->calculator->unitPrice($tariff, 10));

        // Day 20 is genuinely past the boundary -> extrapolates from day 14
        // (price 0, since it was never configured either), not from day 5.
        $this->assertSame(360.0, $this->calculator->unitPrice($tariff, 20));
    }

    // -- Weekend rate: uses the configured tier day, not a hard-coded one ---

    public function test_weekend_always_uses_the_two_day_tariff_by_default(): void
    {
        // tests/run.php:125 ("Weekend always uses two-day tariff"). Days
        // argument (3) is ignored for weekend pricing, exactly like legacy.
        $this->assertSame(200.0, $this->calculator->unitPrice($this->standardTariff(), 3, true));
    }

    public function test_weekend_uses_a_custom_tier_day(): void
    {
        // Invented: ADR 0014, deviation 1 — weekend rate is read from
        // Tariff::weekendTierDay() instead of a hard-coded price_2. With the
        // default tier day (2) nothing changes (case above); this proves the
        // tier is actually configurable.
        $tariff = $this->standardTariff(weekendTierDay: 5);

        $this->assertSame(500.0, $this->calculator->unitPrice($tariff, 3, true));
    }

    // -- total(): quantity multiplier and double rounding --------------------

    public function test_quantity_multiplies_unit_rental_price(): void
    {
        // tests/run.php:128 ("quantity multiplies unit rental price")
        $this->assertSame(400.0, $this->calculator->total($this->standardTariff(), 2, 2));
    }

    public function test_zero_quantity_totals_to_zero(): void
    {
        // Invented: legacy total() clamps quantity with max(0, (float) $quantity).
        $this->assertSame(0.0, $this->calculator->total($this->standardTariff(), 2, 0));
    }

    public function test_fractional_quantity_is_accepted(): void
    {
        // Invented: quantity is cast to float in legacy, no integer rounding.
        $this->assertSame(300.0, $this->calculator->total($this->standardTariff(), 1, 3.0));
    }

    public function test_total_rounds_twice_unit_then_sum(): void
    {
        // Invented, demonstrates rule 6 (double rounding kept as-is). Rounding
        // unitPrice(0.14285714) to 4 decimals first gives 0.1429; multiplying
        // by 7 and rounding the sum again gives 1.0003 — not the 1.0 a single
        // final rounding of the raw product would give.
        $tariff = new Tariff([1 => 0.14285714], tierCount: 1);

        $unit = $this->calculator->unitPrice($tariff, 1);
        $this->assertSame(0.1429, $unit);
        $this->assertSame(1.0003, $this->calculator->total($tariff, 1, 7));
    }

    // -- adjustment(): may be negative ---------------------------------------

    public function test_service_adjustment_bridges_sku_and_rental_price(): void
    {
        // tests/run.php:129
        $this->assertSame(-800.0, $this->calculator->adjustment(200, 1000));
    }

    // -- Rule 7: no currency conversion participates in rental pricing ------

    public function test_total_applies_no_currency_conversion_factor(): void
    {
        // Invented: migration/06-pricing-model.md, Q7 — rental tariffs are
        // always in the shop's base currency (UAH); total() is exactly
        // unitPrice x quantity, no exchange-rate multiplier anywhere.
        $tariff = $this->standardTariff();
        $days = 3;
        $quantity = 4;

        $expected = $this->calculator->unitPrice($tariff, $days) * $quantity;
        $this->assertSame(round($expected, 4), $this->calculator->total($tariff, $days, $quantity));
    }
}
