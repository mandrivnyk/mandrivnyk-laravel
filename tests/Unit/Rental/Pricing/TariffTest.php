<?php

namespace Tests\Unit\Rental\Pricing;

use App\Modules\Rental\Pricing\Tariff;
use PHPUnit\Framework\TestCase;

/**
 * Tariff itself has no direct legacy counterpart (legacy passes a plain
 * array around); its accessors and `hasPriceFor()` are new but built to
 * mirror `shopProkatPricing::unitPrice()`'s own arithmetic — see
 * docs/tasks/P-01-pricing-service.md, "third correction". All cases here
 * are invented for this port.
 */
class TariffTest extends TestCase
{
    public function test_defaults_to_weekend_tier_day_two(): void
    {
        $tariff = new Tariff([1 => 100], tierCount: 1);

        $this->assertSame(2, $tariff->weekendTierDay());
        $this->assertTrue($tariff->isWeekendEnabled());
        $this->assertSame(2, $tariff->weekendBilledDays());
    }

    public function test_max_day_is_the_explicit_tier_count(): void
    {
        $tariff = new Tariff([1 => 100, 5 => 500, 14 => 1400], tierCount: 14);

        $this->assertSame(14, $tariff->maxDay());
    }

    public function test_max_day_is_zero_for_an_empty_tariff(): void
    {
        $tariff = new Tariff([], tierCount: 0);

        $this->assertSame(0, $tariff->maxDay());
    }

    public function test_max_day_ignores_the_highest_present_key_when_steps_are_sparse(): void
    {
        // rental_tariff_tiers stores steps sparsely (docs/architecture/rental-schema.md):
        // an unconfigured or zero-price day is never written as a row. Here the
        // tariff is really configured through day 14, but only days 1 and 5 have
        // a non-zero price stored — the highest present key (5) must not become
        // the boundary, or day 10 would wrongly extrapolate off day 5 instead of
        // pricing at zero (rule 4).
        $tariff = new Tariff([1 => 100, 5 => 500], tierCount: 14);

        $this->assertSame(14, $tariff->maxDay());
    }

    public function test_price_for_day_defaults_to_zero_when_missing(): void
    {
        $tariff = new Tariff([1 => 100], tierCount: 1);

        $this->assertSame(0.0, $tariff->priceForDay(2));
    }

    public function test_has_price_for_within_the_configured_range(): void
    {
        $tariff = new Tariff([1 => 100, 14 => 1400], tierCount: 14, priceNext: 60);

        $this->assertTrue($tariff->hasPriceFor(1));
        $this->assertTrue($tariff->hasPriceFor(14));
    }

    public function test_has_price_for_is_false_for_a_missing_or_zero_step(): void
    {
        $tariff = new Tariff([1 => 100, 5 => 0, 14 => 1400], tierCount: 14, priceNext: 60);

        $this->assertFalse($tariff->hasPriceFor(3)); // missing entirely
        $this->assertFalse($tariff->hasPriceFor(5)); // present but zero
    }

    public function test_has_price_for_extrapolates_beyond_the_largest_step(): void
    {
        $tariff = new Tariff([1 => 100, 14 => 1400], tierCount: 14, priceNext: 60);

        $this->assertTrue($tariff->hasPriceFor(20));
    }

    public function test_has_price_for_is_false_when_the_tariff_is_entirely_unset(): void
    {
        // Mirrors the real "unfilled tariff" product from
        // migration/06-pricing-model.md ("схоже на баг" #2): all steps and
        // price_next are zero/missing, so no day is ever priced.
        $tariff = new Tariff([], tierCount: 0);

        $this->assertFalse($tariff->hasPriceFor(1));
        $this->assertFalse($tariff->hasPriceFor(30));
    }

    public function test_has_price_for_normalizes_zero_and_negative_days_to_one(): void
    {
        $tariff = new Tariff([1 => 100], tierCount: 1, priceNext: 60);

        $this->assertTrue($tariff->hasPriceFor(0));
        $this->assertTrue($tariff->hasPriceFor(-3));
    }
}
