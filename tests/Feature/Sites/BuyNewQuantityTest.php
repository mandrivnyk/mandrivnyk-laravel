<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-625: the product page may say HOW MANY of a new thing are wanted.
 *
 * Two rules meet here and neither gives way. P-614: a new variant is taken up to what is left in stock, a
 * used piece is one thing. And `BuyNewTest`'s own - «the stock is a gate, not a figure for a page»: the
 * number of things on a shelf is not printed, so the field carries no `max` a browser could read. What
 * binds is the server, which reads the stock of the CHOSEN variant again and clamps to it; that is also the
 * only ceiling that can follow a radio button without a script.
 */
class BuyNewQuantityTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Location::create(['code' => 'bq', 'name' => 'Bq', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
    }

    private function shelf(string $slug, ?int $stock, ?int $used = 6000): CatalogueProductVariant
    {
        $product = $this->product($slug);
        if ($used !== null) {
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => $used, 'is_available' => true, 'sort' => 0]);
        }

        return CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 9000, 'is_available' => true,
            'stock' => $stock, 'sort' => 1, 'article' => 'A-'.$slug,
        ]);
    }

    /** @return array<int, int> what the purchase half of the cart holds: variant id => quantity */
    private function sale(): array
    {
        return (array) session('prokat.sale', []);
    }

    public function test_the_field_stands_where_a_new_thing_can_be_bought_and_carries_no_stock(): void
    {
        $this->shelf('bq-stocked', 7347);

        $page = $this->get($this->at('/product/bq-stocked/'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<input type="number" name="quantity" min="1" step="1" value="1"~', $page, 'the field is there');
        $this->assertStringNotContainsString('7347', $page, 'and the stock is still a gate, not a figure for a page');
        $this->assertStringNotContainsString('name="quantity" min="1" max=', $page, 'no ceiling a browser could read the stock from');
        $this->assertStringContainsString('Вживаний екземпляр — один', $page, 'and the page says a used piece is one thing');
    }

    public function test_a_page_with_only_a_used_piece_keeps_the_one_press_purchase(): void
    {
        $product = $this->product('bq-used');
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 6000, 'is_available' => true, 'sort' => 0]);

        $page = $this->get($this->at('/product/bq-used/'))->assertOk()->getContent();

        $this->assertStringNotContainsString('name="quantity"', $page, 'there is one of it, so there is nothing to count');
    }

    public function test_three_of_a_new_thing_go_into_the_cart_as_three(): void
    {
        $variant = $this->shelf('bq-three', 10);

        $this->post($this->at('/cart/buy/'), ['variant' => (string) $variant->id, 'quantity' => '3'])->assertRedirect();

        $this->assertSame([$variant->id => 3], $this->sale());
    }

    public function test_more_than_the_stock_is_clamped_to_the_stock_by_the_server(): void
    {
        $variant = $this->shelf('bq-clamp', 2);

        $this->post($this->at('/cart/buy/'), ['variant' => (string) $variant->id, 'quantity' => '99'])->assertRedirect();

        $this->assertSame([$variant->id => 2], $this->sale(), 'the browser asked for 99 and the shelf holds 2');
    }

    public function test_a_number_that_is_not_a_number_is_one(): void
    {
        $variant = $this->shelf('bq-junk', 10);

        foreach (['', '0', '-5', 'три', '1e9'] as $junk) {
            session()->forget('prokat.sale');
            $this->post($this->at('/cart/buy/'), ['variant' => (string) $variant->id, 'quantity' => $junk])->assertRedirect();
            $this->assertSame([$variant->id => 1], $this->sale(), "quantity=\"{$junk}\"");
        }
    }

    public function test_a_used_piece_ignores_the_number_because_there_is_one_of_it(): void
    {
        $product = $this->product('bq-one');
        $used = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 6000, 'is_available' => true, 'sort' => 0]);

        $this->post($this->at('/cart/buy/'), ['variant' => (string) $used->id, 'quantity' => '4'])->assertRedirect();

        $this->assertSame([$used->id => 1], $this->sale());
    }
}
