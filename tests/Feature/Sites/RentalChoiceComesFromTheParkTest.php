<?php

namespace Tests\Feature\Sites;

use App\Models\User;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Catalogue\RentalChoiceSource;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Cart\CartStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-518, docs/tasks/P-518-the-rental-choice-comes-from-the-park.md (owner's decision 28.10: product by product).
 *
 * THE PREDICATE under test ({@see RentalChoiceSource::of()}): a product is read from the park when it has at
 * least one unit that is not written off and has a non-blank size. Otherwise it stays on the catalogue grid.
 */
class RentalChoiceComesFromTheParkTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private Location $depot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->depot = Location::create(['code' => 'p518', 'name' => 'P518', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
    }

    /**
     * @param  list<string>  $gridLabels  the NEW variants of the catalogue grid
     * @param  list<array{0: ?string, 1?: FleetUnitStatus}>  $units  [size, status]
     */
    private function rentable(string $slug, array $gridLabels, array $units): CatalogueProduct
    {
        $product = $this->product($slug);
        $product->update(['tracks_units' => true]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        foreach ($gridLabels as $sort => $label) {
            $variant = CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 1000, 'is_available' => true, 'sort' => $sort,
            ]);
            $variant->translations()->create(['locale' => 'uk', 'name' => $label]);
            $variant->translations()->create(['locale' => 'ru', 'name' => $label]);
        }
        foreach ($units as $n => $unit) {
            FleetUnit::create([
                'catalogue_product_id' => $product->id, 'inventory_no' => $slug.'-'.$n, 'size' => $unit[0],
                'current_location_id' => $this->depot->id, 'status' => $unit[1] ?? FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
            ]);
        }

        return $product->fresh();
    }

    /** The rental form only: the page's buying list (P-507) legitimately prints the catalogue's own variants. */
    private function page(string $slug): string
    {
        $html = $this->get($this->at('/product/'.$slug.'/'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<form method="post"[^>]*data-cart-add>.*?</form>~s', $html, $form), 'the rental form is on the page');

        return $form[0];
    }

    /** @return list<string> the values of the options of the rental choice, or [] when there is no such select */
    private function selectValues(string $html, string $name): array
    {
        if (! preg_match('~<select name="'.$name.'" required>(.*?)</select>~s', $html, $select)) {
            return [];
        }
        preg_match_all('~<option value="([^"]+)">~', $select[1], $m);

        return $m[1];
    }

    private function add(string $slug, array $extra = []): TestResponse
    {
        return $this->post($this->at('/cart/add/'), array_merge([
            'product' => $slug, 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1,
        ], $extra));
    }

    public function test_the_list_comes_from_the_park_three_units_of_two_sizes_are_two_rows(): void
    {
        // The grid says 165/175/185; the park holds 42 and 43 only. The page must say 42 and 43.
        $this->rentable('p518-boots', ['Розмір: 165 см', 'Розмір: 175 см', 'Розмір: 185 см'], [['42'], ['42'], ['43']]);

        $html = $this->page('p518-boots');

        $this->assertSame(['42', '43'], $this->selectValues($html, 'size'));
        $this->assertSame([], $this->selectValues($html, 'variant'), 'and the grid is not posted at all');
        $this->assertStringContainsString('>Розмір: 43<', $html);
        $this->assertStringNotContainsString('Розмір: 165', $html, 'a grid size the park does not hold is never offered');
    }

    public function test_a_written_off_unit_is_never_shown_even_when_it_is_the_only_one_of_its_size(): void
    {
        $this->rentable('p518-skis', [], [['165'], ['175'], ['185', FleetUnitStatus::WrittenOff]]);

        $this->assertSame(['165', '175'], $this->selectValues($this->page('p518-skis'), 'size'));
    }

    public function test_equal_units_merge_into_one_row_whatever_their_spacing_and_case(): void
    {
        $this->rentable('p518-merge', [], [['M'], [' m '], ['L'], ['XL  '], ['xl']]);

        $this->assertSame(['L', 'M', 'XL'], $this->selectValues($this->page('p518-merge'), 'size'));
    }

    public function test_only_units_that_are_ready_are_offered_but_a_unit_in_repair_still_keeps_the_product_on_the_park(): void
    {
        // 44 is in repair: not offered, yet the park knows sizes, so the grid (which has 44) is NOT consulted.
        $product = $this->rentable('p518-repair', ['Розмір: 40', 'Розмір: 41', 'Розмір: 44'], [['40'], ['41'], ['44', FleetUnitStatus::Repair]]);

        $this->assertSame(RentalChoiceSource::PARK, RentalChoiceSource::of($product));
        $this->assertSame(['40', '41'], $this->selectValues($this->page('p518-repair'), 'size'));
    }

    public function test_a_park_that_knows_sizes_but_has_nothing_to_choose_between_offers_nothing_and_never_falls_to_the_grid(): void
    {
        // The grid has two labels - on the old code this product would ask. The park can hand over one size.
        $this->rentable('p518-one', ['Розмір: 165 см', 'Розмір: 175 см'], [['42'], ['43', FleetUnitStatus::Repair]]);
        // And a park whose every sized unit is out for repair: still the park, still nothing, still not the grid.
        $this->rentable('p518-none-ready', ['Розмір: 165 см', 'Розмір: 175 см'], [['42', FleetUnitStatus::Repair], ['43', FleetUnitStatus::Cleaning]]);

        foreach (['p518-one', 'p518-none-ready'] as $slug) {
            $html = $this->page($slug);
            $this->assertStringNotContainsString('<select name="size"', $html, $slug);
            $this->assertStringNotContainsString('<select name="variant"', $html, $slug.': no fall to the grid');
            $this->assertStringNotContainsString('Розмір: 165', $html, $slug);
            // The visitor is not asked, and the request goes in without a choice.
            $this->add($slug)->assertRedirect();
        }
        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringNotContainsString(__('sites.cart.variant_needed', [], 'uk'), $cart);
        $this->assertStringNotContainsString('cart__variant', $cart);
    }

    public function test_an_empty_park_stays_on_the_grid_and_a_park_without_sizes_too(): void
    {
        // The two sides of the predicate: no units at all, and units that know no size (or only a written-off one).
        $a = $this->rentable('p518-empty', ['Розмір: 165 см', 'Розмір: 175 см'], []);
        $b = $this->rentable('p518-nosize', ['Розмір: 165 см', 'Розмір: 175 см'], [[null], ['  '], ['']]);
        $c = $this->rentable('p518-offsized', ['Розмір: 165 см', 'Розмір: 175 см'], [[null], ['42', FleetUnitStatus::WrittenOff]]);

        foreach ([$a, $b, $c] as $product) {
            $this->assertSame(RentalChoiceSource::GRID, RentalChoiceSource::of($product), $product->slug);
            $ids = $product->variants->sortBy('sort')->pluck('id')->map(fn ($id) => (string) $id)->all();
            $this->assertSame($ids, $this->selectValues($this->page($product->slug), 'variant'), $product->slug.': the grid, as before this card');
            $this->assertSame([], $this->selectValues($this->page($product->slug), 'size'));
        }
    }

    public function test_the_grid_is_the_old_behaviour_a_park_product_has_no_variant_to_post(): void
    {
        $product = $this->rentable('p518-post', ['Розмір: 165 см', 'Розмір: 175 см'], [['42'], ['43']]);
        $variantOfTheGrid = $product->variants->first()->id;

        // A grid id is not an answer for a product read from the park; neither is a size the park does not hold.
        $this->add('p518-post', ['variant' => $variantOfTheGrid])->assertRedirect();
        $this->add('p518-post', ['size' => '165'])->assertRedirect();

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString(__('sites.cart.variant_needed', [], 'uk'), $cart);
        $this->assertStringContainsString('cart__empty', $cart, 'nothing went in');
    }

    public function test_the_chosen_size_reaches_the_order_line(): void
    {
        $this->rentable('p518-order', ['Розмір: 165 см', 'Розмір: 175 см'], [['42'], ['43']]);
        $this->rentable('p518-grid', ['Розмір: 165 см', 'Розмір: 175 см'], []);
        $grid = CatalogueProduct::query()->where('slug', 'p518-grid')->first();
        $gridVariant = $grid->variants->sortBy('sort')->values()[1];

        $this->add('p518-order', ['size' => ' 43 '])->assertRedirect();
        $this->add('p518-grid', ['variant' => $gridVariant->id])->assertRedirect();

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('<p class="cart__variant">Розмір: 43</p>', $cart);

        $this->get($this->at('/checkout/'))->assertOk();
        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));

        $items = OrderItem::query()->where('kind', 'rental')->orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertSame('43', $items[0]->size, 'the size the visitor picked stands in the order line');
        $this->assertNull($items[0]->catalogue_product_variant_id, 'and it is not a catalogue variant');
        $this->assertNull($items[1]->size, 'a grid line carries no size');
        $this->assertSame($gridVariant->id, $items[1]->catalogue_product_variant_id, 'and keeps its variant, as P-494 made it');
    }

    public function test_two_sizes_are_two_lines_and_the_same_size_adds_up(): void
    {
        $this->rentable('p518-lines', [], [['42'], ['43']]);

        $this->add('p518-lines', ['size' => '42']);
        $this->add('p518-lines', ['size' => '43']);
        $this->add('p518-lines', ['size' => '42', 'quantity' => 2]);

        $lines = (new CartStore(app('session.store')))->all();
        $this->assertSame([3, 1], array_values(array_map(fn (array $l): int => $l['quantity'], $lines)));
    }

    public function test_the_admin_says_where_each_product_reads_its_list_from(): void
    {
        $park = $this->rentable('p518-adm-park', [], [['42'], ['43'], ['44', FleetUnitStatus::WrittenOff]]);
        $grid = $this->rentable('p518-adm-grid', ['Розмір: 165 см', 'Розмір: 175 см'], [[null]]);
        $user = User::factory()->staff()->create();

        $html = $this->actingAs($user)->get(EditCatalogueProduct::getUrl(['record' => $park->getRouteKey()]))->assertOk()->getContent();
        $this->assertStringContainsString('Перелік розмірів на вітрині береться з парку: 42, 43', $html);
        $this->assertStringNotContainsString('44', strip_tags(substr($html, (int) strpos($html, 'adm-rental-choice-source'), 400)), 'the written-off size is not listed');

        $html = $this->actingAs($user)->get(EditCatalogueProduct::getUrl(['record' => $grid->getRouteKey()]))->assertOk()->getContent();
        $this->assertStringContainsString('береться з каталожної сітки', $html);
        $this->assertStringNotContainsString('береться з парку', $html);
    }
}
