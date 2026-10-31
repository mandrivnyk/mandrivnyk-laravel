<?php

namespace Tests\Feature\Sites;

use App\Models\User;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Catalogue\RentalChoiceSource;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Cart\CartStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use LogicException;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-518 (owner's decision 28.10: product by product), rewritten for P-538: the park names a VARIANT, not a size.
 *
 * THE PREDICATE under test ({@see RentalChoiceSource::of()}): a product is read from the park when it has at
 * least one unit that is not written off and names its variant. Otherwise it stays on the catalogue grid.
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
     * @param  list<string>  $gridLabels  the NEW variants of the product, by index
     * @param  list<array{0: ?int, 1?: FleetUnitStatus}>  $units  [index of the variant the unit names (null = names none), status]
     */
    private function rentable(string $slug, array $gridLabels, array $units): CatalogueProduct
    {
        $product = $this->product($slug);
        $product->update(['tracks_units' => true]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        $variants = [];
        foreach ($gridLabels as $sort => $label) {
            $variant = CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 1000, 'is_available' => true, 'sort' => $sort,
            ]);
            $variant->translations()->create(['locale' => 'uk', 'name' => $label]);
            $variant->translations()->create(['locale' => 'ru', 'name' => $label]);
            $variants[$sort] = $variant;
        }
        foreach ($units as $n => $unit) {
            FleetUnit::create([
                'catalogue_product_id' => $product->id, 'inventory_no' => $slug.'-'.$n,
                'catalogue_product_variant_id' => $unit[0] === null ? null : $variants[$unit[0]]->id,
                'current_location_id' => $this->depot->id, 'status' => $unit[1] ?? FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
            ]);
        }

        return $product->fresh();
    }

    /** @return list<string> the variant ids, as the option values of the grid, in the product's order */
    private function variantIds(CatalogueProduct $product, array $indexes): array
    {
        $all = $product->variants->sortBy('sort')->values();

        return array_map(fn (int $i): string => (string) $all[$i]->id, $indexes);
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

    public function test_the_list_comes_from_the_park_three_units_of_two_variants_are_two_rows(): void
    {
        // The grid has three colours; the park holds two of them, one of them twice. The page must say two.
        $product = $this->rentable('p538-tent', ['Колір: зелений', 'Колір: пісочний', 'Колір: червоний'], [[0], [0], [1]]);

        $html = $this->page('p538-tent');

        $this->assertSame($this->variantIds($product, [0, 1]), $this->selectValues($html, 'variant'));
        $this->assertStringContainsString('>Колір: зелений<', $html);
        $this->assertStringNotContainsString('Колір: червоний', $html, 'a grid variant the park does not hold is never offered');
    }

    public function test_two_units_of_one_variant_are_one_row_and_two_different_ones_are_two(): void
    {
        $same = $this->rentable('p538-same', ['Колір: зелений', 'Колір: пісочний'], [[0], [0]]);
        $apart = $this->rentable('p538-apart', ['Колір: зелений', 'Колір: пісочний'], [[0], [1]]);

        // Two units of one variant: one entry, so no choice is asked at all.
        $this->assertCount(1, RentalChoiceSource::variants($same, 'uk'));
        $this->assertSame([], $this->selectValues($this->page('p538-same'), 'variant'));
        $this->assertCount(2, RentalChoiceSource::variants($apart, 'uk'));
        $this->assertSame($this->variantIds($apart, [0, 1]), $this->selectValues($this->page('p538-apart'), 'variant'));
    }

    public function test_the_label_is_the_catalogues_own_and_two_variants_that_read_alike_are_one_row(): void
    {
        $product = $this->rentable('p538-label', ['Колір: зелений', 'Колір: зелений', 'Розмір: 165 см'], [[0], [1], [2]]);

        $labels = array_column(RentalChoiceSource::variants($product, 'uk'), 'label');
        $this->assertSame(['Колір: зелений', 'Розмір: 165 см'], $labels);
        $this->assertSame($product->variants->sortBy('sort')->values()->map(fn ($v) => VariantsBlockPresenter::variantColumnLabel($v, 'uk'))->unique()->values()->all(), $labels);
    }

    public function test_a_written_off_unit_is_never_shown_even_when_it_is_the_only_one_of_its_variant(): void
    {
        $product = $this->rentable('p538-off', ['Колір: зелений', 'Колір: пісочний', 'Колір: червоний'], [[0], [1], [2, FleetUnitStatus::WrittenOff]]);

        $this->assertSame($this->variantIds($product, [0, 1]), $this->selectValues($this->page('p538-off'), 'variant'));
    }

    public function test_a_written_off_unit_does_not_switch_the_product_to_the_park(): void
    {
        $product = $this->rentable('p538-offonly', ['Колір: зелений', 'Колір: пісочний'], [[0, FleetUnitStatus::WrittenOff]]);

        $this->assertSame(RentalChoiceSource::GRID, RentalChoiceSource::of($product));
        // P-570: the grid is no source of the storefront's choice, so «not the park» now means no choice at all.
        $this->assertSame([], $this->selectValues($this->page('p538-offonly'), 'variant'));
        $this->assertStringNotContainsString('name="variant"', $this->page('p538-offonly'));
    }

    public function test_only_units_that_are_ready_are_offered_but_a_unit_in_repair_still_keeps_the_product_on_the_park(): void
    {
        // The third colour is in repair: not offered, yet the park names variants, so the grid is NOT consulted.
        $product = $this->rentable('p538-repair', ['Колір: а', 'Колір: б', 'Колір: в'], [[0], [1], [2, FleetUnitStatus::Repair]]);

        $this->assertSame(RentalChoiceSource::PARK, RentalChoiceSource::of($product));
        $this->assertSame($this->variantIds($product, [0, 1]), $this->selectValues($this->page('p538-repair'), 'variant'));
    }

    public function test_a_park_with_one_ready_variant_shows_it_chosen_and_a_park_with_none_ready_shows_nothing(): void
    {
        // P-570 (was: «one variant = nothing»): exactly one entry is shown already chosen, as information.
        $one = $this->rentable('p538-one', ['Колір: а', 'Колір: б'], [[0], [1, FleetUnitStatus::Repair]]);
        $this->rentable('p538-none-ready', ['Колір: а', 'Колір: б'], [[0, FleetUnitStatus::Repair], [1, FleetUnitStatus::Cleaning]]);

        $html = $this->page('p538-one');
        $this->assertStringNotContainsString('<select', $html, 'no fall to the grid, and no list to open');
        $this->assertStringContainsString('<input type="hidden" name="variant" value="'.$this->variantIds($one, [0])[0].'">', $html);
        $this->assertStringContainsString('Колір: а', $html);
        $this->assertStringNotContainsString('Колір: б', $html);
        $this->add('p538-one', ['variant' => $this->variantIds($one, [0])[0]])->assertRedirect();

        $html = $this->page('p538-none-ready');
        $this->assertStringNotContainsString('name="variant"', $html, 'a park with nothing ready says nothing, and never falls to the grid');
        $this->assertStringNotContainsString('Колір: а', $html);
        $this->add('p538-none-ready')->assertRedirect();
        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringNotContainsString(__('sites.cart.variant_needed', [], 'uk'), $cart);
    }

    public function test_an_empty_park_and_a_park_that_names_no_variant_offer_no_choice_although_the_predicate_says_grid(): void
    {
        // No units at all; units that name none; a written-off unit that names one.
        $a = $this->rentable('p538-empty', ['Колір: а', 'Колір: б'], []);
        $b = $this->rentable('p538-nolink', ['Колір: а', 'Колір: б'], [[null, FleetUnitStatus::Ready], [null], [null, FleetUnitStatus::Ready]]);
        $c = $this->rentable('p538-offlinked', ['Колір: а', 'Колір: б'], [[null], [0, FleetUnitStatus::WrittenOff]]);

        foreach ([$a, $b, $c] as $product) {
            // The predicate is the ADMIN's (P-518) and stays; the storefront no longer reads the grid (P-570).
            $this->assertSame(RentalChoiceSource::GRID, RentalChoiceSource::of($product), $product->slug);
            $this->assertStringNotContainsString('name="variant"', $this->page($product->slug), $product->slug.': no choice');
        }
    }

    public function test_a_variant_of_another_product_is_refused_on_create_and_on_update(): void
    {
        $mine = $this->rentable('p538-mine', ['Колір: а', 'Колір: б'], [[0]]);
        $other = $this->rentable('p538-other', ['Колір: чужий'], []);
        $foreign = $other->variants->first();

        try {
            FleetUnit::create([
                'catalogue_product_id' => $mine->id, 'inventory_no' => 'p538-forged', 'catalogue_product_variant_id' => $foreign->id,
                'current_location_id' => $this->depot->id, 'status' => FleetUnitStatus::Ready,
            ]);
            $this->fail('a unit named a variant of another product');
        } catch (LogicException $e) {
            $this->assertStringContainsString('P-538', $e->getMessage());
        }
        $this->assertSame(0, FleetUnit::query()->where('inventory_no', 'p538-forged')->count());

        $unit = $mine->fleetUnits->first();
        try {
            $unit->update(['catalogue_product_variant_id' => $foreign->id]);
            $this->fail('a unit was re-pointed to a variant of another product');
        } catch (LogicException $e) {
            $this->assertStringContainsString('P-538', $e->getMessage());
        }
        $this->assertNotSame($foreign->id, $unit->fresh()->catalogue_product_variant_id);

        // And its own variant is accepted, the link emptied again too.
        $unit->update(['catalogue_product_variant_id' => $mine->variants->sortBy('sort')->values()[1]->id]);
        $unit->update(['catalogue_product_variant_id' => null]);
        $this->assertNull($unit->fresh()->catalogue_product_variant_id);
    }

    public function test_a_variant_the_park_does_not_hold_is_not_an_answer(): void
    {
        $product = $this->rentable('p538-post', ['Колір: а', 'Колір: б', 'Колір: в'], [[0], [1]]);
        $notHeld = $product->variants->sortBy('sort')->values()[2]->id;

        $this->add('p538-post', ['variant' => $notHeld])->assertRedirect();
        $this->add('p538-post', ['size' => '42'])->assertRedirect();

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString(__('sites.cart.variant_needed', [], 'uk'), $cart);
        $this->assertStringContainsString('cart__empty', $cart, 'nothing went in');
    }

    public function test_the_chosen_variant_reaches_the_order_line_by_the_ordinary_way(): void
    {
        $product = $this->rentable('p538-order', ['Колір: а', 'Колір: б'], [[0], [1]]);
        $chosen = $product->variants->sortBy('sort')->values()[1];

        $this->add('p538-order', ['variant' => $chosen->id])->assertRedirect();

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('<p class="cart__variant">Колір: б</p>', $cart);

        $this->get($this->at('/checkout/'))->assertOk();
        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));

        $item = OrderItem::query()->where('kind', 'rental')->firstOrFail();
        $this->assertSame($chosen->id, $item->catalogue_product_variant_id);
        $this->assertNull($item->size, 'nothing fills the size any more');
    }

    public function test_two_variants_are_two_lines_and_the_same_variant_adds_up(): void
    {
        $product = $this->rentable('p538-lines', ['Колір: а', 'Колір: б'], [[0], [1]]);
        [$a, $b] = $product->variants->sortBy('sort')->values()->pluck('id')->all();

        $this->add('p538-lines', ['variant' => $a]);
        $this->add('p538-lines', ['variant' => $b]);
        $this->add('p538-lines', ['variant' => $a, 'quantity' => 2]);

        $lines = (new CartStore(app('session.store')))->all();
        $this->assertSame([3, 1], array_values(array_map(fn (array $l): int => $l['quantity'], $lines)));
    }

    public function test_the_admin_says_where_each_product_reads_its_list_from(): void
    {
        $park = $this->rentable('p538-adm-park', ['Колір: а', 'Колір: б', 'Колір: в'], [[0], [1], [2, FleetUnitStatus::WrittenOff]]);
        $grid = $this->rentable('p538-adm-grid', ['Колір: а', 'Колір: б'], [[null]]);
        $user = User::factory()->staff()->create();

        $html = $this->actingAs($user)->get(EditCatalogueProduct::getUrl(['record' => $park->getRouteKey()]))->assertOk()->getContent();
        $this->assertStringContainsString('Перелік на вітрині береться з парку: Колір: а; Колір: б', $html);
        $this->assertStringNotContainsString('Колір: в', strip_tags(substr($html, (int) strpos($html, 'adm-rental-choice-source'), 400)), 'the written-off variant is not listed');
        $this->assertStringNotContainsString('додає в перелік', $html, 'P-570: the admin does not promise the sale variants in the choice');

        $html = $this->actingAs($user)->get(EditCatalogueProduct::getUrl(['record' => $grid->getRouteKey()]))->assertOk()->getContent();
        $this->assertStringContainsString('Перелік на вітрині не з парку', $html);
        $this->assertStringNotContainsString('береться з парку', $html);
        // P-570 narrowed: an empty park means NO choice. The admin said «вибір показують нові на продаж» for a while
        // after that was taken back, and nothing guarded the sentence - this does.
        $this->assertStringContainsString('вибору на вітрині немає зовсім', $html);
        $this->assertStringContainsString('у вибір оренди не йдуть', $html);
        $this->assertStringNotContainsString('додає в перелік', $html);
    }

    public function test_the_unit_screen_offers_only_this_products_variants_under_the_storefronts_label(): void
    {
        $mine = $this->rentable('p538-screen', ['Колір: а', 'Колір: б'], [[0, FleetUnitStatus::Ready]]);
        $other = $this->rentable('p538-screen-other', ['Колір: чужий'], []);
        // P-541: the list offers used rows only, so this fixture's rows are used ones (the saved link is not narrowed).
        $mine->variants()->update(['condition' => 'used']);
        $other->variants()->update(['condition' => 'used']);
        $user = User::factory()->fullAccess()->create();

        $options = FleetUnitResource::variantOptions($mine->id);
        $this->assertSame(['Колір: а', 'Колір: б'], array_values($options));
        $this->assertSame($mine->variants->pluck('id')->sort()->values()->all(), collect(array_keys($options))->sort()->values()->all());
        $this->assertSame([], FleetUnitResource::variantOptions(0));

        // A real request: the edit screen of the unit opens and the list shows the variant.
        $unit = $mine->fleetUnits->first();
        $this->actingAs($user)->get(FleetUnitResource::getUrl('edit', ['record' => $unit]))->assertOk();
        $this->assertStringNotContainsString('Колір: чужий', $this->actingAs($user)->get(FleetUnitResource::getUrl('edit', ['record' => $unit]))->getContent());
        Livewire::test(EditFleetUnit::class, ['record' => $unit->getRouteKey()])
            ->assertFormSet(['catalogue_product_variant_id' => $unit->catalogue_product_variant_id]);

        $list = $this->actingAs($user)->get(FleetUnitResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringContainsString('Колір: а', $list);
    }
}
