<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Catalogue\PurchaseOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-389: "perhaps buying is cheaper". The rule, as production runs it (legacy
 * `shopProkatPurchaseOfferPolicy::shouldShow`, threshold 70): rental >= used x 70 / 100, inclusive.
 * Every answer here is a real HTTP request.
 */
class PurchaseOfferTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** Measured on production 2026-10-20 (P-385; the Russian body is legacy's default, lib/config/messages.php:17). */
    private const TEXTS = [
        '' => ['Можливо, вигідніше купити', 'Вартість вибраного прокату зрівнялася з ціною цього вживаного спорядження. Ви можете придбати його й залишити собі.'],
        '/ru' => ['Возможно, выгоднее купить', 'Стоимость выбранного проката сравнялась с ценой этого б/у снаряжения. Вы можете купить его и оставить себе.'],
    ];

    /** A product whose first day costs $day1 and which has a used variant at $used (null: none). */
    private function make(string $slug, int $day1, ?int $used): void
    {
        $product = $this->product($slug);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 10, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => $day1 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '5000', 'is_available' => true, 'sort' => 0]);
        if ($used !== null) {
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => (string) $used, 'is_available' => true, 'sort' => 1]);
        }
    }

    /** The answer's body, with the header folded in as `offer` (true) so that the cases read plainly. @return array<string, mixed> */
    private function ask(string $slug, int $quantity = 1, string $prefix = ''): array
    {
        return $this->fold($this->postJson($this->at($prefix.'/product/'.$slug.'/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-05', 'quantity' => $quantity])->assertOk());
    }

    /** @return array<string, mixed> */
    private function fold(TestResponse $response): array
    {
        $keys = collect($response->json())->keys()->sort()->values()->all();
        $this->assertTrue(
            in_array($keys, [['days', 'days_text', 'deposit', 'deposit_part', 'deposit_text', 'total', 'unit_price', 'weekend'], ['days', 'days_text', 'deposit', 'deposit_part', 'deposit_text', 'offer', 'total', 'unit_price', 'weekend']], true),
            'the body is the eight declared fields (P-492 added deposit_text, P-508 days_text), plus `offer` and nothing else when the offer shows; got: '.implode(', ', $keys)
        );

        return $response->json();
    }

    public function test_the_edge_69_percent_no_70_percent_yes_71_percent_yes(): void
    {
        $this->make('offer-69', 69, 100);
        $this->make('offer-70', 70, 100);
        $this->make('offer-71', 71, 100);

        $this->assertArrayNotHasKey('offer', $this->ask('offer-69'));
        $this->assertTrue($this->ask('offer-70')['offer']);
        $this->assertTrue($this->ask('offer-71')['offer']);
        $this->assertSame(70, $this->ask('offer-70')['total']);
    }

    public function test_the_threshold_scales_with_the_quantity_and_the_deposit_is_not_in_the_sum(): void
    {
        // Deposit is 5000 here: were it in the sum, 69 would pass at once.
        $this->make('offer-q69', 69, 100);
        $this->make('offer-q70', 70, 100);

        $this->assertArrayNotHasKey('offer', $this->ask('offer-q69', 2));
        $this->assertTrue($this->ask('offer-q70', 2)['offer']);
        $this->assertArrayNotHasKey('offer', $this->ask('offer-q69', 5000));
    }

    public function test_the_ratio_climbs_with_the_period(): void
    {
        $this->make('offer-days', 100, 1000);
        $url = $this->at('/product/offer-days/calculate/');
        $six = $this->fold($this->postJson($url, ['from' => '2031-03-04', 'to' => '2031-03-10', 'quantity' => 1]));
        $seven = $this->fold($this->postJson($url, ['from' => '2031-03-04', 'to' => '2031-03-11', 'quantity' => 1]));

        $this->assertSame(600, $six['total']);
        $this->assertArrayNotHasKey('offer', $six);
        $this->assertSame(700, $seven['total']);
        $this->assertTrue($seven['offer']);
    }

    public function test_without_a_used_price_there_is_no_offer_however_large_the_rental(): void
    {
        $this->make('offer-none', 100000, null);
        $this->make('offer-zero', 100000, 0);

        foreach (['offer-none', 'offer-zero'] as $slug) {
            $answer = $this->ask($slug, 9);
            $this->assertSame(900000, $answer['total']);
            $this->assertArrayNotHasKey('offer', $answer, $slug);
            foreach (self::TEXTS as $prefix => [$title, $body]) {
                $html = $this->get($this->at($prefix.'/product/'.$slug.'/'))->assertOk()->getContent();
                $this->assertStringNotContainsString('data-calculator-offer', $html);
                $this->assertStringNotContainsString($title, $html);
            }
        }
    }

    public function test_both_texts_are_on_the_page_of_a_product_with_a_used_price_in_both_languages(): void
    {
        $this->make('offer-text', 70, 100);

        foreach (self::TEXTS as $prefix => [$title, $body]) {
            $html = $this->get($this->at($prefix.'/product/offer-text/'))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('~<div class="calculator__offer" data-calculator-offer hidden>\s*<strong>'.preg_quote($title, '~').'</strong>\s*<p>'.preg_quote($body, '~').'</p>~u', $html, "'{$prefix}'");
        }
    }

    public function test_the_used_price_is_the_one_the_page_prints_and_no_second_one_is_computed(): void
    {
        $this->make('offer-source', 70, 100);
        $html = $this->get($this->at('/product/offer-source/'))->assertOk()->getContent();
        // P-507: the used price stands in its row of the one purchase list now, not in a line of its own.
        $this->assertMatchesRegularExpression('~<span class="sale-offers__price">100~u', $html);

        $this->assertFalse(PurchaseOffer::applies(69, 100, 1));
        $this->assertTrue(PurchaseOffer::applies(70, 100, 1));
        $this->assertFalse(PurchaseOffer::applies(1000000, null, 1));
        $this->assertFalse(PurchaseOffer::applies(1000000, 0, 1));
    }

    public function test_the_words_say_nothing_of_the_park(): void
    {
        $stems = ['наявн', 'парк', 'склад', 'запас', 'залишк', 'вільн', 'свобод', 'налич', 'остатк', 'остал', 'шту', 'одиниц', 'единиц'];
        $this->make('offer-park', 70, 100);

        foreach (array_keys(self::TEXTS) as $prefix) {
            // The block as the page really prints it, not the constants above.
            $html = $this->get($this->at($prefix.'/product/offer-park/'))->assertOk()->getContent();
            $this->assertSame(1, preg_match('~<div class="calculator__offer".*?</div>~su', $html, $block), "'{$prefix}': the block is on the page");
            $text = mb_strtolower(strip_tags($block[0]));
            $this->assertGreaterThan(80, mb_strlen($text), 'a real block, not an empty one');
            foreach ($stems as $stem) {
                $this->assertStringNotContainsString($stem, $text, "'{$prefix}': {$stem}");
            }
        }
    }
}
