<?php

namespace Tests\Feature\Sites;

use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-629, the owner's review of 06.11: the card of the home page named what a USED piece costs and said
 * nothing about a new one, though the product page offers both under «Що купити».
 *
 * The two claims that matter are the SOURCE and the SILENCE. The price must be the first offer of
 * {@see NewForSale} - the same rule the product page follows, with its stock and
 * its sanity check (P-483, P-570) - and where there is no such offer the line is not written at all. A card
 * that advertises a price the product page will not sell is worse than a card that says nothing.
 *
 * Not to be confused with `sale` (P-478): that is the price of a thing which is only SOLD and never let
 * out, and it stands instead of the rent, not under it.
 */
class HomeCardBuyRowsTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** A rentable product in the set the home page prints, with a used piece and - optionally - a new one. */
    private function card(string $slug, ?int $new, ?int $stock = 4): void
    {
        $product = $this->product($slug, uk: 'Намет туристичний');
        $product->update(['is_rentable' => true]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        foreach ([2 => 390, 5 => 600, 10 => 1150] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
        $used = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3600, 'is_available' => true, 'sort' => 1]);
        $product->update(['main_variant_id' => $used->id]);
        if ($new !== null) {
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $new, 'stock' => $stock, 'is_available' => true, 'sort' => 0]);
        }

        $set = CatalogueCollection::firstOrCreate(['slug' => 'promo'], ['legacy_id' => 'promo', 'sort' => 1]);
        $set->entries()->create(['catalogue_product_id' => $product->id, 'sort' => 0, 'legacy_id' => 'promo:'.$slug]);
    }

    private function home(): string
    {
        return $this->get($this->at('/'))->assertOk()->getContent();
    }

    public function test_a_card_names_the_price_of_a_new_piece_under_the_used_one(): void
    {
        $this->card('home-both', new: 5190);

        $html = $this->home();

        $this->assertStringContainsString('Купити б/в — 3 600 грн', $html);
        $this->assertStringContainsString('Купити нове — 5 190 грн', $html);
        // Two rows, not one line with both: the owner asked for the new one UNDER the used one.
        // P-629 (the owner's thirteenth note of 06.11): two LINES of words and ONE button. Both led to the
        // same page, so the second button said nothing and made the block two strips tall.
        $this->assertSame(1, substr_count($html, 'class="buy-rows"'), 'one block of buying');
        $this->assertSame(1, substr_count($html, 'class="buy-lines"'), 'with the two lines inside it');
        $this->assertSame(1, preg_match_all('~<div class="buy-rows">.*?</div>~s', $html, $block));
        $this->assertSame(1, substr_count($block[0][0], '>Купити<'), 'and ONE button for both lines');
        $this->assertLessThan(strpos($html, 'Купити нове'), strpos($html, 'Купити б/в'), 'the used one first');
    }

    public function test_a_card_says_nothing_about_a_new_piece_when_there_is_no_offer(): void
    {
        $this->card('home-used-only', new: null);

        $html = $this->home();

        $this->assertStringContainsString('Купити б/в — 3 600 грн', $html);
        $this->assertStringNotContainsString('Купити нове', $html);
    }

    /**
     * The rule, not merely the field: NewForSale does not offer a new variant without stock (P-483), and the
     * card must not either - the product page would refuse to sell it.
     */
    public function test_a_new_piece_with_no_stock_is_not_named(): void
    {
        $this->card('home-no-stock', new: 5190, stock: 0);

        $html = $this->home();

        $this->assertStringNotContainsString('Купити нове', $html);
        $this->assertStringNotContainsString('5 190', $html);
    }

    /**
     * And the 26.10 rule of P-483 reaches the card through the same door: a new piece cheaper than the used
     * one is not offered anywhere, so the home page does not quote it either.
     */
    public function test_a_new_piece_cheaper_than_the_used_one_is_not_named(): void
    {
        $this->card('home-cheap-new', new: 1200);

        $html = $this->home();

        $this->assertStringNotContainsString('Купити нове', $html);
        $this->assertStringNotContainsString('1 200', $html);
    }
}
