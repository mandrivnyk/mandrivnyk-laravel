<?php

namespace Tests\Unit\Rental\Pricing;

use App\Modules\Rental\Pricing\DepositResolver;
use PHPUnit\Framework\TestCase;

/**
 * Ported from `shopProkatProductPolicy::depositPrice()`
 * (../legacy/prokat/wa-apps/shop/plugins/prokat/lib/classes/shopProkatProductPolicy.class.php:32-36),
 * with the null-vs-zero deviation from ADR 0014 (deviation 2): legacy uses a
 * stored `0` as a "no override" sentinel, which makes an explicit zero
 * deposit impossible; here `null` means "inherit", `0.0` is a real deposit.
 */
class DepositResolverTest extends TestCase
{
    private DepositResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new DepositResolver();
    }

    public function test_explicit_deposit_overrides_the_fallback_price(): void
    {
        // Adapted from tests/run.php:452 ("individual deposit overrides the
        // supplied default price"); value and outcome unchanged, only the
        // calling convention differs (no sanitize() step here).
        $this->assertSame(3900.5, $this->resolver->resolve(3900.5, 5420));
    }

    public function test_null_deposit_inherits_the_fallback_price(): void
    {
        // Adapted from tests/run.php:453 ("zero deposit inherits the
        // supplied default price"). Legacy reaches this via a stored 0;
        // here the equivalent "no override" input is null (ADR 0014).
        $this->assertSame(5420.0, $this->resolver->resolve(null, 5420));
    }

    public function test_explicit_zero_deposit_is_a_real_zero(): void
    {
        // Invented: this is precisely the behaviour ADR 0014 deviation 2
        // introduces and legacy could never express — ported code must NOT
        // reproduce the legacy sentinel here.
        $this->assertSame(0.0, $this->resolver->resolve(0.0, 5420));
    }

    public function test_deposit_rounds_to_two_decimal_places(): void
    {
        // Invented: rule 5 — deposit rounding is 2 decimals, unlike
        // PriceCalculator's 4-decimal rounding.
        $this->assertSame(3900.51, $this->resolver->resolve(3900.505, 0));
    }

    public function test_negative_deposit_clamps_to_zero(): void
    {
        // Invented: ported from shopProkatProductPolicy::money()'s
        // round(max(0, ...), 2) clamp, applied here to the explicit branch too.
        $this->assertSame(0.0, $this->resolver->resolve(-50.0, 100));
    }

    public function test_negative_fallback_price_clamps_to_zero(): void
    {
        // Invented: same clamp applied on the inherited branch.
        $this->assertSame(0.0, $this->resolver->resolve(null, -50.0));
    }
}
