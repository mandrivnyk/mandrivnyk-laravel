<?php

namespace Tests\Unit\Rental\Etl;

use App\Modules\Rental\Etl\LegacyUsedPricePolicy;
use PHPUnit\Framework\TestCase;

/**
 * Pins the label-matching rule of
 * `shopProkatPurchaseOfferPolicy::usedPriceFromSkus()`
 * (../legacy/prokat/wa-apps/shop/plugins/prokat/lib/classes/shopProkatPurchaseOfferPolicy.class.php:39).
 *
 * The point of this file is the `[ув]` class: `б/в` (бувший у вжитку) and
 * `б/у` are the same abbreviation, so narrowing the pattern to one letter
 * would silently drop used prices — and with them the deposits computed
 * from those prices.
 */
class LegacyUsedPricePolicyTest extends TestCase
{
    /**
     * @param  list<array{0: string, 1: float}>  $skus  [label, price]
     * @return list<object>
     */
    private function skus(array $skus): array
    {
        return array_map(
            fn (array $sku) => (object) ['name' => $sku[0], 'sku' => null, 'price' => $sku[1], 'available' => 1],
            $skus,
        );
    }

    private function priceOf(string $label): ?float
    {
        return LegacyUsedPricePolicy::usedPrice($this->skus([[$label, 400.0]]));
    }

    public function test_both_spellings_of_the_abbreviation_are_priced(): void
    {
        $this->assertSame(400.0, $this->priceOf('Намет б/у'));
        $this->assertSame(400.0, $this->priceOf('Намет б/в'));
    }

    public function test_the_separator_may_be_a_dot_or_a_space(): void
    {
        $this->assertSame(400.0, $this->priceOf('Намет б.у'));
        $this->assertSame(400.0, $this->priceOf('Намет б.в'));
        $this->assertSame(400.0, $this->priceOf('Намет б у'));
        $this->assertSame(400.0, $this->priceOf('Намет б в'));
    }

    public function test_the_spelled_out_words_are_priced(): void
    {
        $this->assertSame(400.0, $this->priceOf('Намет вживаний'));
        $this->assertSame(400.0, $this->priceOf('Намет вживана'));
        $this->assertSame(400.0, $this->priceOf('Tent used'));
    }

    public function test_matching_ignores_case(): void
    {
        $this->assertSame(400.0, $this->priceOf('Намет Б/У'));
        $this->assertSame(400.0, $this->priceOf('Намет Б/В'));
    }

    public function test_an_unmarked_label_is_ignored(): void
    {
        $this->assertNull($this->priceOf('Намет двомісний'));
        $this->assertNull($this->priceOf('Намет бувалий'));  // marker letters inside a longer word
        $this->assertNull($this->priceOf('Tent unused'));    // "used" inside a longer word
    }

    public function test_the_minimum_is_taken_across_both_spellings(): void
    {
        $this->assertSame(300.0, LegacyUsedPricePolicy::usedPrice($this->skus([
            ['Намет б/у', 700.0],
            ['Намет б/в', 300.0],
            ['Намет вживаний', 500.0],
            ['Намет новий', 50.0],
        ])));
    }

    public function test_an_unavailable_sku_is_skipped(): void
    {
        $skus = $this->skus([['Намет б/в', 300.0], ['Намет б/у', 700.0]]);
        $skus[0]->available = 0;

        $this->assertSame(700.0, LegacyUsedPricePolicy::usedPrice($skus));
    }

    public function test_a_zero_price_does_not_count_as_a_used_price(): void
    {
        $this->assertNull(
            LegacyUsedPricePolicy::usedPrice($this->skus([['Намет б/в', 0.0]])),
            'a zero-priced used SKU leaves the price unknown, not free',
        );
    }

    /**
     * E-06, docs/tasks/E-06-product-variants-etl.md: `matchesUsedLabel()`
     * is the regex alone, deliberately without the availability filter
     * `usedCandidates()`/`usedPrice()` apply — a б/в-marked SKU that got
     * pulled from sale is still б/в for classification purposes, even
     * though it can no longer *price* a used offer. Today's legacy data
     * has zero unavailable rental SKUs (measured 2026-09-25), so this case
     * cannot be caught against live data — only a fixture proves the two
     * rules actually differ.
     */
    public function test_matches_used_label_ignores_availability(): void
    {
        $this->assertTrue(
            LegacyUsedPricePolicy::matchesUsedLabel('Намет б/в', null),
            'a б/в-marked SKU is used regardless of its price',
        );
        $this->assertTrue(
            LegacyUsedPricePolicy::matchesUsedLabel('Намет б/в', 'ART-1'),
        );
    }

    public function test_matches_used_label_reads_both_name_and_code(): void
    {
        $this->assertTrue(LegacyUsedPricePolicy::matchesUsedLabel('Намет', 'ART-б/в'));
        $this->assertFalse(LegacyUsedPricePolicy::matchesUsedLabel('Намет двомісний', 'ART-1'));
    }

    public function test_matches_used_label_handles_null_and_blank_input(): void
    {
        $this->assertFalse(LegacyUsedPricePolicy::matchesUsedLabel(null, null));
        $this->assertFalse(LegacyUsedPricePolicy::matchesUsedLabel('', ''));
        $this->assertFalse(LegacyUsedPricePolicy::matchesUsedLabel('   ', null));
    }
}
