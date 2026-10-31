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
 * P-570 (owner 31.10, twice): the variant choice in the calculator is the PARK and nothing else. A first reading of
 * the card made it «the park plus the new variants really for sale», and on a product with an empty park that filled
 * the list with new-for-sale pieces - exactly the complaint the card was opened for. So the two blocks of the page
 * are held apart here, in one file: the calculator asks only about the park, while the buying list below it keeps
 * printing the used pieces and the new variants on real offer.
 */
class TheChoiceIsOnlyTheParkTest extends TestCase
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

    /** A unit in the park that names its variant - the only thing that puts a variant into the choice. */
    private function unit(CatalogueProduct $product, CatalogueProductVariant $variant, string $no, FleetUnitStatus $status = FleetUnitStatus::Ready): void
    {
        FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => $no, 'catalogue_product_variant_id' => $variant->id,
            'current_location_id' => $this->depot->id, 'status' => $status, 'acquired_at' => '2024-05-01',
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

    public function test_a_new_variant_really_for_sale_is_a_row_of_the_buying_list_and_still_no_choice(): void
    {
        // The flip of this card: with stock left and a sane price this variant IS on offer - and renting still asks nothing,
        // because the park is empty. This is the product the owner found on the live storefront (id 44, Alaska-450).
        $p = $this->product570('p570-sale-only');
        $used = $this->variant($p, 'used', 'Колір: зелений', null, 700, 1);
        $sold = $this->variant($p, 'new', 'Розмір: 165 см', 5, 1990, 2);

        $html = $this->html('p570-sale-only');
        $form = $this->form($html);

        $this->assertSame([], RentalVariants::choices($p->fresh(), 'uk'), 'an empty park is an empty choice');
        $this->assertStringNotContainsString('name="variant"', $form, 'the calculator asks nothing and carries nothing');
        $this->assertStringNotContainsString('<select', $form);

        $rows = SaleOffers::of($p->fresh(), 'uk');
        $this->assertSame([$used->id, $sold->id], array_column($rows, 'id'), 'the buying list did not move: the used piece and the new one on offer');
        $this->assertStringContainsString('Розмір: 165 см', $html, 'it is printed - as something to BUY, not to rent');
    }

    public function test_legacy_noise_is_no_choice_no_row_and_stays_in_the_database(): void
    {
        $p = $this->product570('p570-empty');
        $this->variant($p, 'used', 'Колір: зелений', null, 700, 1);
        $noise = [
            $this->variant($p, 'new', 'Колір: червоний', 0, 1990, 2),
            $this->variant($p, 'new', 'Колір: синій', 0, 1990, 3),
        ];

        $html = $this->html('p570-empty');

        $this->assertSame([], RentalVariants::choices($p->fresh(), 'uk'));
        $this->assertStringNotContainsString('name="variant"', $this->form($html));
        $this->assertStringNotContainsString('Колір: червоний', $html, 'no new row for a stock-0 variant');
        $this->assertStringNotContainsString('Колір: синій', $html);
        $this->assertStringContainsString('Колір: зелений', $html, 'the used row of the buying list did not move');
        foreach ($noise as $v) {
            $this->assertDatabaseHas('catalogue_product_variants', ['id' => $v->id, 'stock' => 0]);
        }
        $this->assertSame(3, CatalogueProductVariant::query()->where('catalogue_product_id', $p->id)->count());
    }

    public function test_the_park_is_the_source_and_what_is_for_sale_does_not_join_it(): void
    {
        $p = $this->product570('p570-both');
        $park = $this->variant($p, 'used', 'Колір: хакі', null, 700, 1);
        $this->unit($p, $park, 'p570-both-1');
        $onSale = $this->variant($p, 'new', 'Колір: пісочний', 4, 1990, 2);

        $this->assertSame([['id' => $park->id, 'label' => 'Колір: хакі']], RentalVariants::choices($p->fresh(), 'uk'), 'the park alone');
        $this->assertSame([$park->id, $onSale->id], array_column(SaleOffers::of($p->fresh(), 'uk'), 'id'), 'and both are still for sale');

        $form = $this->form($this->html('p570-both'));
        $this->assertStringContainsString('Колір: хакі', $form);
        $this->assertStringNotContainsString('Колір: пісочний', $form, 'what is on sale is not offered for rent');
    }

    public function test_exactly_one_park_variant_is_shown_already_chosen_with_no_select(): void
    {
        $p = $this->product570('p570-one');
        $v = $this->variant($p, 'used', 'Розмір: 165 см', null, 700, 1);
        $this->unit($p, $v, 'p570-one-1');
        $this->variant($p, 'new', 'Розмір: 170 см', 9, 1990, 2);

        $form = $this->form($this->html('p570-one'));

        $this->assertStringNotContainsString('<select', $form);
        $this->assertStringContainsString('<input type="hidden" name="variant" value="'.$v->id.'">', $form);
        $this->assertStringContainsString('Розмір: 165 см', $form);
        $this->assertStringNotContainsString('Розмір: 170 см', $form, 'the one on sale is no second entry');
        $this->assertFalse(RentalVariants::needsChoice($p->fresh(), 'uk'));
        $this->assertSame($v->id, RentalVariants::chosen($p->fresh(), 'uk', (string) $v->id));
    }

    public function test_a_park_whose_units_are_not_ready_offers_nothing(): void
    {
        $p = $this->product570('p570-repair');
        $v = $this->variant($p, 'used', 'Розмір: 165 см', null, 700, 1);
        $this->unit($p, $v, 'p570-repair-1', FleetUnitStatus::Repair);

        $this->assertSame([], RentalVariants::choices($p->fresh(), 'uk'), 'nothing is ready to hand over');
        $this->assertStringNotContainsString('name="variant"', $this->form($this->html('p570-repair')));
    }

    public function test_the_one_park_entry_goes_into_the_cart_by_the_ordinary_way(): void
    {
        $p = $this->product570('p570-cart');
        $v = $this->variant($p, 'used', 'Розмір: 165 см', null, 700, 1);
        $this->unit($p, $v, 'p570-cart-1');

        $this->post($this->at('/cart/add/'), ['product' => 'p570-cart', 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1, 'variant' => $v->id])->assertRedirect();

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('<p class="cart__variant">Розмір: 165 см</p>', $cart);
    }

    public function test_two_park_variants_stay_a_choice_and_the_one_on_sale_is_not_among_them(): void
    {
        $p = $this->product570('p570-many');
        $khaki = $this->variant($p, 'used', 'Колір: хакі', null, 700, 1);
        $this->unit($p, $khaki, 'p570-many-1');
        $sand = $this->variant($p, 'used', 'Колір: пісочний', null, 700, 2);
        $this->unit($p, $sand, 'p570-many-2');
        $this->variant($p, 'new', 'Колір: новий', 4, 1990, 3);

        $form = $this->form($this->html('p570-many'));

        $this->assertStringContainsString('<select name="variant" required>', $form);
        preg_match_all('~<option value="(\d+)">~', $form, $m);
        $this->assertSame([(string) $khaki->id, (string) $sand->id], $m[1], 'the two of the park, in the catalogue\'s order');
        $this->assertStringNotContainsString('<input type="hidden" name="variant"', $form);
        $this->assertTrue(RentalVariants::needsChoice($p->fresh(), 'uk'));
        $this->assertNull(RentalVariants::chosen($p->fresh(), 'uk', '999999'));
    }
}
