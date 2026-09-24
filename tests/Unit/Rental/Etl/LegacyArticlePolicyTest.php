<?php

namespace Tests\Unit\Rental\Etl;

use App\Modules\Rental\Etl\LegacyArticlePolicy;
use PHPUnit\Framework\TestCase;

/**
 * docs/tasks/E-04-product-identifiers-etl.md. Pure fixture test, no legacy
 * database and no app database (CLAUDE.md: "Тести не ходять у легасі-базу"):
 * `LegacyArticlePolicy::resolve()` takes plain arrays/objects in, returns an
 * `ArticleResolution` out.
 */
class LegacyArticlePolicyTest extends TestCase
{
    /**
     * @param  list<array{0: string, 1: ?string, 2: float, 3?: bool}>  $skus  [name, sku, price, available=true]
     * @return list<object>
     */
    private function usedPriceSkus(array $skus): array
    {
        return array_map(
            fn (array $sku) => (object) [
                'name' => $sku[0],
                'sku' => $sku[1],
                'price' => $sku[2],
                'available' => ($sku[3] ?? true) ? 1 : 0,
            ],
            $skus,
        );
    }

    public function test_the_code_of_the_only_used_marked_sku_is_taken(): void
    {
        $resolution = LegacyArticlePolicy::resolve(
            $this->usedPriceSkus([['Намет б/в', 'TRT-030', 400.0]]),
            ['TRT-030'],
        );

        $this->assertSame('TRT-030', $resolution->article);
        $this->assertFalse($resolution->conflict);
    }

    public function test_the_code_of_the_minimum_priced_used_marked_sku_is_taken_when_all_agree(): void
    {
        $resolution = LegacyArticlePolicy::resolve(
            $this->usedPriceSkus([
                ['Намет б/у', 'ART-A', 700.0],
                ['Намет б.у', 'ART-A', 300.0],
                ['Намет вживаний', 'ART-A', 500.0],
            ]),
            ['ART-A'],
        );

        $this->assertSame('ART-A', $resolution->article);
        $this->assertFalse($resolution->conflict, 'every б/в SKU carries the same code -> no conflict');
    }

    public function test_disagreeing_codes_among_used_marked_skus_are_flagged_but_the_minimum_priced_one_wins(): void
    {
        $resolution = LegacyArticlePolicy::resolve(
            $this->usedPriceSkus([
                ['Палатка б/в', 'EXPENSIVE', 900.0],
                ['Палатка б/в', 'CHEAP', 400.0],
            ]),
            ['EXPENSIVE', 'CHEAP'],
        );

        $this->assertSame('CHEAP', $resolution->article, 'the code of the SKU used_price is taken from (minimum price)');
        $this->assertTrue($resolution->conflict);
    }

    public function test_a_blank_code_on_the_used_marked_sku_stays_null_and_does_not_fall_back(): void
    {
        $resolution = LegacyArticlePolicy::resolve(
            $this->usedPriceSkus([['Намет б/в', null, 400.0]]),
            // Every other SKU on the product shares one code, but a б/в
            // candidate exists, so step 2 must never run.
            ['SAME', 'SAME'],
        );

        $this->assertNull($resolution->article);
        $this->assertFalse($resolution->conflict, 'only one distinct non-blank code (none) among б/в SKUs -> no conflict');
    }

    public function test_a_whitespace_only_code_is_treated_as_blank(): void
    {
        $resolution = LegacyArticlePolicy::resolve(
            $this->usedPriceSkus([['Намет б/в', '   ', 400.0]]),
            ['   '],
        );

        $this->assertNull($resolution->article);
    }

    public function test_an_unavailable_used_marked_sku_is_not_a_candidate(): void
    {
        $skus = $this->usedPriceSkus([
            ['Намет б/в', 'IGNORED', 300.0, false],
            ['Намет б/в', 'TAKEN', 700.0],
        ]);

        $resolution = LegacyArticlePolicy::resolve($skus, ['IGNORED', 'TAKEN']);

        $this->assertSame('TAKEN', $resolution->article);
    }

    public function test_falls_back_to_a_code_shared_by_every_sku_when_there_is_no_used_marked_sku(): void
    {
        $resolution = LegacyArticlePolicy::resolve(
            $this->usedPriceSkus([['Намет новий', 'NEW-1', 500.0]]), // not б/в-marked -> no candidate
            ['SHARED', 'SHARED', 'SHARED'],
        );

        $this->assertSame('SHARED', $resolution->article);
        $this->assertFalse($resolution->conflict);
    }

    public function test_fallback_does_not_fire_when_sku_codes_differ(): void
    {
        $resolution = LegacyArticlePolicy::resolve([], ['ART-B1', 'ART-B2']);

        $this->assertNull($resolution->article);
    }

    public function test_fallback_does_not_fire_when_a_sku_code_is_blank(): void
    {
        $resolution = LegacyArticlePolicy::resolve([], ['  ']);

        $this->assertNull($resolution->article);
    }

    public function test_no_skus_at_all_is_null(): void
    {
        $resolution = LegacyArticlePolicy::resolve([], []);

        $this->assertNull($resolution->article);
        $this->assertFalse($resolution->conflict);
    }

    public function test_a_zero_priced_used_marked_sku_is_not_a_candidate(): void
    {
        // Same sentinel as LegacyUsedPricePolicy: price 0 means "unknown",
        // not "free" — the SKU is not a б/в candidate at all, so the rule
        // falls through to step 2, which here also fails (two SKU codes,
        // not one) and lands on null rather than picking 'ZERO' up.
        $resolution = LegacyArticlePolicy::resolve(
            $this->usedPriceSkus([['Намет б/в', 'ZERO', 0.0]]),
            ['ZERO', 'OTHER'],
        );

        $this->assertNull($resolution->article);
    }
}
