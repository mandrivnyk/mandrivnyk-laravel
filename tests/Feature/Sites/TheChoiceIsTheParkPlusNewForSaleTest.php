<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Catalogue\RentalVariants;
use App\Modules\Sites\Catalogue\SaleOffers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-570 (owner 31.10): the variant choice is the park's named variants PLUS the new variants really for sale, and
 * nothing else. The grid is a source nowhere; legacy noise (stock 0) is not offered and stays in the database.
 */
class TheChoiceIsTheParkPlusNewForSaleTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private Location $depot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->depot = Location::create(['code' => 'p570', 'name' => 'P570', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
    }

    private function product570(string $slug): CatalogueProduct
    {
        $product = $this->product($slug);
        $product->update(['tracks_units' => true]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }

        return $product;
    }

    private function variant(CatalogueProduct $product, string $condition, string $label, ?int $stock, int $price = 1000, int $sort = 1): CatalogueProductVariant
    {
        $v = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => $condition, 'price' => $price, 'is_available' => true,
            'stock' => $stock, 'sort' => $sort,
        ]);
        $v->translations()->create(['locale' => 'uk', 'name' => $label]);
        $v->translations()->create(['locale' => 'ru', 'name' => $label]);

        return $v;
    }

    private function unit(CatalogueProduct $product, CatalogueProductVariant $variant, string $no): void
    {
        FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => $no, 'catalogue_product_variant_id' => $variant->id,
            'current_location_id' => $this->depot->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function html(string $slug): string
    {
        return $this->get($this->at('/product/'.$slug.'/'))->assertOk()->getContent();
    }

    private function form(string $html): string
    {
        $this->assertSame(1, preg_match('~<form method="post"[^>]*data-cart-add>.*?</form>~s', $html, $m));

        return $m[0];
    }

    public function test_a_product_with_no_park_and_no_new_in_stock_shows_no_choice_and_no_new_row_but_keeps_its_variants(): void
    {
        $p = $this->product570('p570-empty');
        $this->variant($p, 'used', 'Колір: зелений', null, 700, 1);
        $noise = [
            $this->variant($p, 'new', 'Колір: червоний', 0, 1990, 2),
            $this->variant($p, 'new', 'Колір: синій', 0, 1990, 3),
        ];

        $html = $this->html('p570-empty');
        $form = $this->form($html);

        $this->assertStringNotContainsString('name="variant"', $form, 'the calculator asks nothing and carries nothing');
        $this->assertStringNotContainsString('<select', $form);
        $this->assertSame([], RentalVariants::choices($p->fresh(), 'uk'));
        $this->assertStringNotContainsString('Колір: червоний', $html, 'no new row for a stock-0 variant');
        $this->assertStringNotContainsString('Колір: синій', $html);
        $this->assertStringContainsString('Колір: зелений', $html, 'the used row of the buying list did not move');
        foreach ($noise as $v) {
            $this->assertDatabaseHas('catalogue_product_variants', ['id' => $v->id, 'stock' => 0]);
        }
        $this->assertSame(3, CatalogueProductVariant::query()->where('catalogue_product_id', $p->id)->count());
    }

    public function test_a_new_variant_with_real_stock_is_in_the_choice_and_in_the_buying_list(): void
    {
        $p = $this->product570('p570-stock');
        $real = $this->variant($p, 'new', 'Розмір: 165 см', 5, 1990, 1);
        $this->variant($p, 'new', 'Розмір: 170 см', 0, 1990, 2);

        $this->assertSame([['id' => $real->id, 'label' => 'Розмір: 165 см']], RentalVariants::choices($p->fresh(), 'uk'));
        $rows = SaleOffers::of($p->fresh(), 'uk');
        $this->assertCount(1, $rows, 'only the new variant NewForSale offers is printed');
        $this->assertSame($real->id, $rows[0]['id']);
        $this->assertTrue($rows[0]['available']);
    }

    public function test_a_new_variant_whose_price_is_held_back_is_not_offered(): void
    {
        $p = $this->product570('p570-price');
        $this->variant($p, 'used', 'Б/в', null, 2000, 1);
        $this->variant($p, 'new', 'Колір: дешевий', 9, 1200, 2);

        $this->assertSame([], RentalVariants::choices($p->fresh(), 'uk'));
        $this->assertStringNotContainsString('Колір: дешевий', $this->html('p570-price'));
    }

    public function test_exactly_one_entry_is_shown_already_chosen_with_no_select(): void
    {
        $p = $this->product570('p570-one');
        $v = $this->variant($p, 'used', 'Розмір: 165 см', null, 700, 1);
        $this->unit($p, $v, 'p570-one-1');
        $this->variant($p, 'new', 'Розмір: 170 см', 0, 1990, 2);

        $form = $this->form($this->html('p570-one'));

        $this->assertStringNotContainsString('<select', $form);
        $this->assertStringContainsString('<input type="hidden" name="variant" value="'.$v->id.'">', $form);
        $this->assertStringContainsString('Розмір: 165 см', $form);
        $this->assertStringNotContainsString('Розмір: 170 см', $form);
        $this->assertFalse(RentalVariants::needsChoice($p->fresh(), 'uk'));
        $this->assertSame($v->id, RentalVariants::chosen($p->fresh(), 'uk', (string) $v->id));
    }

    public function test_the_one_entry_goes_into_the_cart_by_the_ordinary_way(): void
    {
        $p = $this->product570('p570-cart');
        $v = $this->variant($p, 'new', 'Розмір: 165 см', 3, 1990, 1);

        $this->post($this->at('/cart/add/'), ['product' => 'p570-cart', 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1, 'variant' => $v->id])->assertRedirect();

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('<p class="cart__variant">Розмір: 165 см</p>', $cart);
    }

    public function test_two_entries_stay_a_choice_park_and_new_for_sale_together(): void
    {
        $p = $this->product570('p570-many');
        $parkVariant = $this->variant($p, 'used', 'Колір: хакі', null, 700, 1);
        $this->unit($p, $parkVariant, 'p570-many-1');
        $newVariant = $this->variant($p, 'new', 'Колір: пісочний', 4, 1990, 2);
        $this->variant($p, 'new', 'Колір: шум', 0, 1990, 3);

        $form = $this->form($this->html('p570-many'));

        $this->assertStringContainsString('<select name="variant" required>', $form);
        preg_match_all('~<option value="(\d+)">~', $form, $m);
        $this->assertSame([(string) $parkVariant->id, (string) $newVariant->id], $m[1]);
        $this->assertStringNotContainsString('<input type="hidden" name="variant"', $form);
        $this->assertTrue(RentalVariants::needsChoice($p->fresh(), 'uk'));
        $this->assertNull(RentalVariants::chosen($p->fresh(), 'uk', '999999'));
    }
}
