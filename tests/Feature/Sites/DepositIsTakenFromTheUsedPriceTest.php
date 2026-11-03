<?php

namespace Tests\Feature\Sites;

use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Rental\Deposit\DepositRule;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-464: the deposit on the storefront is the one the order stores - legacy's
 * `depositPrice($tariff, $used_price > 0 ? $used_price : <product price>)`: the price of the used variant
 * when there is one, the new variant's price only otherwise. Five surfaces and the order read ONE number.
 * The mismatch this test stands against was measured on 25.10: 79 products showed a deposit other than
 * the one the order stored, through exactly this rule.
 */
class DepositIsTakenFromTheUsedPriceTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** slug => [new price, used price or null] */
    private const PRODUCTS = [
        'dep-both' => ['5130', '3600'],
        'dep-new-only' => ['4384', null],
        'dep-used-dearer' => ['2000', '2600'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['sites.prokat.price_table.minimum_products' => 1]);

        $category = $this->category('dep');
        foreach (self::PRODUCTS as $slug => [$new, $used]) {
            $product = $this->product($slug);
            $category->products()->attach($product->id, ['sort' => 0]);
            $product->update(['catalogue_category_id' => $category->id]);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 30, 'tier_count' => 14]);
            foreach ([1 => 100, 2 => 150, 3 => 200, 7 => 500, 14 => 900] as $day => $price) {
                $tariff->tiers()->create(['day' => $day, 'price' => $price]);
            }
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $new, 'is_available' => true, 'sort' => 0]);
            if ($used !== null) {
                CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => $used, 'is_available' => true, 'sort' => 1]);
            }
        }
    }

    /** slug => the number the rule gives: used when there is one, else the new price */
    private function expected(): array
    {
        $out = [];
        foreach (self::PRODUCTS as $slug => [$new, $used]) {
            $out[$slug] = (int) ($used ?? $new);
        }

        return $out;
    }

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', strip_tags($html));
    }

    public function test_the_product_page_prints_production_line_with_the_share_for_each_document(): void
    {
        foreach ($this->expected() as $slug => $deposit) {
            $html = $this->get($this->at('/product/'.$slug.'/'))->assertOk()->getContent();
            preg_match('~<p class="deposit[^"]*">(.*?)</p>~s', $html, $m);
            $n = fn (int $v) => number_format($v, 0, '', ' ');
            $part = $n((int) round($deposit / 2));
            $this->assertSame(
                'Застава: '.$n($deposit).' грн АБО вод. посв. + '.$part.' грн АБО закорд. паспорт (біом.) + '.$part.' грн',
                // P-492: the parts are spans (each unbreakable), so the TEXT is what this compares - the words, not the markup.
                trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace("\u{00a0}", ' ', $m[1])))),
                $slug
            );
        }
        $ru = $this->get($this->at('/ru/product/dep-both/'))->getContent();
        preg_match('~<p class="[^"]*deposit[^"]*">(.*?)</p>~s', $ru, $plate);
        $this->assertStringContainsString('Залог: 3 600 грн ИЛИ вод. права + 1 800 грн', trim(preg_replace('/\s+/u', ' ', strip_tags($plate[1] ?? ''))));
    }

    public function test_a_product_with_no_priced_variant_has_no_deposit_never_zero_and_the_calculator_says_a_dash(): void
    {
        $product = $this->product('dep-none');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 30, 'tier_count' => 14]);
        $tariff->tiers()->create(['day' => 1, 'price' => 100]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => null, 'is_available' => true, 'sort' => 0]);

        $html = $this->get($this->at('/product/dep-none/'))->assertOk()->getContent();
        $this->assertStringNotContainsString('class="deposit', $html);
        $this->assertStringNotContainsString('0 грн АБО', $html);

        $answer = $this->postJson($this->at('/product/dep-none/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-05', 'quantity' => 2])->assertOk()->json();
        $this->assertNull($answer['deposit']);
        $this->assertNull($answer['deposit_part']);
    }

    public function test_the_listing_card_and_the_price_table_say_the_same_number(): void
    {
        $html = $this->get($this->at('/category/dep/'))->assertOk()->getContent();

        preg_match('~<section class="rental-price-table">.*?</section>~s', $html, $section);
        $table = preg_replace('~>\s+<~', '><', $section[0] ?? '');
        $this->assertNotSame('', $table, 'the table is printed');

        foreach ($this->expected() as $slug => $deposit) {
            preg_match('~<li[^>]*>\s*<a href="/product/'.$slug.'/"[^>]*>.*?</li>~s', $html, $card);
            $this->assertStringContainsString('Застава: '.number_format($deposit, 0, '', ' ').' грн АБО вод. посв. + ', $this->text($card[0]), $slug.': card');
            preg_match('~<th scope="row"><a href="/product/'.$slug.'/"[^>]*>[^<]*</a></th>(?:<td>[^<]*</td>){7}<td>([^<]*)</td>~', $table, $row);
            $this->assertSame(number_format($deposit, 0, '', ' ').' грн', trim(str_replace("\u{00a0}", ' ', $row[1])), $slug.': price table');
        }
    }

    public function test_the_calculator_multiplies_the_deposit_by_the_quantity_and_the_share_is_a_share_of_that_sum(): void
    {
        foreach ($this->expected() as $slug => $deposit) {
            foreach ([1, 2, 3] as $quantity) {
                $answer = $this->postJson($this->at('/product/'.$slug.'/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => $quantity])->assertOk()->json();
                $this->assertSame($deposit * $quantity, $answer['deposit'], "{$slug} x{$quantity}");
                $this->assertSame((int) round($deposit * $quantity / 2), $answer['deposit_part'], "{$slug} x{$quantity}: half of the multiplied sum");
            }
        }
        $html = $this->get($this->at('/product/dep-both/'))->getContent();
        $this->assertStringNotContainsString('за одиницю', $html, 'both numbers are totals now, the label does not say "per unit"');
        // P-492: the calculator is given the WORDS, not the pieces to glue: no document list and no "or" in the DOM.
        $this->assertStringNotContainsString('data-documents', $html);
        $this->assertStringNotContainsString('data-text-or', $html);
        $answer = $this->postJson($this->at('/product/dep-both/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 2])->assertOk()->json();
        $this->assertSame('АБО вод. посв. + '.number_format((int) round($answer['deposit'] / 2), 0, '', ' ').' грн', $answer['deposit_text']['parts'][0]['text']);
        $ruAnswer = $this->postJson($this->at('/ru/product/dep-both/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 2])->assertOk()->json();
        $this->assertStringStartsWith('ИЛИ вод. права + ', $ruAnswer['deposit_text']['parts'][0]['text']);
    }

    public function test_the_cart_the_page_and_the_order_agree_on_the_deposit_of_a_line(): void
    {
        foreach ($this->expected() as $slug => $deposit) {
            $this->post($this->at('/cart/add/'), ['product' => $slug, 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 2])->assertRedirect();
        }

        // P-493: the cart shows ONE deposit - the strip's, for the whole cart - so the agreement is checked on
        // the sum. What each line contributes is still unit x quantity, and the order's own number below proves
        // it line by line.
        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        preg_match_all('~class="deposit__sum">([^<]*)~u', $cart, $m);
        $shown = array_map(fn (string $cell) => (int) preg_replace('/\D/', '', $cell), $m[1]);
        $this->assertSame([2 * array_sum(array_values($this->expected()))], $shown, 'unit x quantity, the unit being the rule\'s');

        $rule = new DepositRule(50, [], []);
        foreach ($this->expected() as $slug => $deposit) {
            $product = CatalogueProduct::where('slug', $slug)->first();
            $this->assertSame(number_format(2 * $deposit, 2, '.', ''), CreateOrder::lineDeposit(['product' => $product, 'quantity' => 2], $rule), $slug.': what the order stores');
        }
    }
}
