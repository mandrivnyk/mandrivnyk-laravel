<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Catalogue\RentalChoiceSource;
use App\Modules\Rental\Catalogue\VariantLanguageGap;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\CreateFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Sites\Catalogue\RentalVariants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-556: a variant with no label is no answer. The state of the bug does not exist on dev (measured 29.10: no unit
 * points at an unnamed variant; unit 2 holds NULL), so every test BUILDS it: a used row with no translation at all.
 *
 * Both guards: the screen offers nothing that cannot be read, and the predicate does not believe a unit that points at it.
 */
class NamelessVariantTest extends TestCase
{
    use RefreshDatabase;

    private Location $depot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->depot = Location::create(['code' => 'p556', 'name' => 'P556', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function product(string $slug): CatalogueProduct
    {
        return CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function variant(CatalogueProduct $p, string $condition, ?string $uk, int $sort = 1, ?string $ru = null): CatalogueProductVariant
    {
        $v = CatalogueProductVariant::create(['catalogue_product_id' => $p->id, 'condition' => $condition, 'is_available' => true, 'sort' => $sort]);
        if ($uk !== null) {
            $v->translations()->create(['locale' => 'uk', 'name' => $uk]);
        }
        if ($ru !== null) {
            $v->translations()->create(['locale' => 'ru', 'name' => $ru]);
        }

        return $v;
    }

    private function unit(CatalogueProduct $p, ?CatalogueProductVariant $v, string $no = 'u1', FleetUnitStatus $status = FleetUnitStatus::Ready): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $p->id, 'inventory_no' => $p->slug.'-'.$no, 'catalogue_product_variant_id' => $v?->id,
            'current_location_id' => $this->depot->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    public function test_an_unnamed_variant_is_not_in_the_list_and_not_even_when_the_unit_already_holds_it(): void
    {
        $p = $this->product('p556-list');
        $named = $this->variant($p, 'used', 'Колір: а', 1);
        $bare = $this->variant($p, 'used', null, 2);

        $this->assertSame([$named->id => 'Колір: а'], FleetUnitResource::variantOptions($p->id));
        $this->assertSame([$named->id => 'Колір: а'], FleetUnitResource::variantOptions($p->id, $bare->id), 'the saved link does not smuggle it back');
        $this->assertSame(1, FleetUnitResource::unnamedUsedCount($p->id));
    }

    public function test_a_variant_named_in_one_language_only_is_still_named(): void
    {
        $p = $this->product('p556-ru');
        $ru = $this->variant($p, 'used', null, 1, 'Цвет: хаки');

        $this->assertSame([$ru->id => 'Цвет: хаки'], FleetUnitResource::variantOptions($p->id));
        $this->assertSame(0, FleetUnitResource::unnamedUsedCount($p->id));
    }

    public function test_the_only_variant_does_not_select_itself_when_it_has_no_name(): void
    {
        $p = $this->product('p556-sole');
        $this->variant($p, 'used', null);
        $unit = $this->unit($p, null);

        $this->assertNull(FleetUnitResource::soleVariantOf($p->id));
        Livewire::test(CreateFleetUnit::class)->fillForm(['catalogue_product_id' => $p->id])
            ->assertSet('data.catalogue_product_variant_id', null);
        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->assertSet('data.catalogue_product_variant_id', null);
    }

    public function test_the_screen_says_what_is_missing_and_where_to_put_it_right_over_http(): void
    {
        $p = $this->product('p556-say');
        $this->variant($p, 'used', 'Названий', 1);
        $this->variant($p, 'used', null, 2);
        $unit = $this->unit($p, null);

        $html = html_entity_decode($this->get(FleetUnitResource::getUrl('edit', ['record' => $unit]))->assertOk()->getContent());

        $this->assertStringContainsString('У списку немає б/в-рядків без назви (1)', $html);
        $this->assertStringContainsString('Назвіть їх на картці товару', $html);
    }

    public function test_a_unit_that_holds_an_unnamed_variant_is_told_so_on_its_card(): void
    {
        $p = $this->product('p556-held');
        $bare = $this->variant($p, 'used', null);
        $unit = $this->unit($p, $bare);

        $html = html_entity_decode($this->get(FleetUnitResource::getUrl('edit', ['record' => $unit]))->assertOk()->getContent());

        $this->assertStringContainsString(VariantLanguageGap::UNNAMED_VARIANT, $html);
        $this->assertStringNotContainsString('немає української назви', $html, 'the neighbouring sentence is not said instead');
    }

    public function test_nothing_is_said_when_every_used_row_has_a_name(): void
    {
        $p = $this->product('p556-quiet');
        $this->variant($p, 'used', 'Названий');

        Livewire::test(CreateFleetUnit::class)->fillForm(['catalogue_product_id' => $p->id])
            ->assertDontSee('без назви');
    }

    public function test_a_unit_that_points_at_an_unnamed_variant_leaves_the_product_off_the_park(): void
    {
        $p = $this->product('p556-grid');
        $bare = $this->variant($p, 'used', null);
        $this->variant($p, 'new', 'Колір: а', 2, 'Колір: а');
        $this->variant($p, 'new', 'Колір: б', 3, 'Колір: б');
        $this->unit($p, $bare);

        $p = $p->fresh();
        $this->assertSame(RentalChoiceSource::GRID, RentalChoiceSource::of($p));
        // P-570: the choice is the park alone, and this park names no variant - so nothing is offered, whatever the catalogue holds.
        $this->assertSame([], RentalVariants::choices($p, 'uk'), 'the unnamed park offers nothing and the grid is not read');
        $this->assertSame('Варіант не названо', RentalChoiceSource::listWord($p, 1));
    }

    public function test_one_named_unit_beside_the_unnamed_one_still_reads_from_the_park(): void
    {
        $p = $this->product('p556-park');
        $bare = $this->variant($p, 'used', null, 1);
        $named = $this->variant($p, 'used', 'Колір: а', 2);
        $this->unit($p, $bare, 'u1');
        $this->unit($p, $named, 'u2');

        $this->assertSame(RentalChoiceSource::PARK, RentalChoiceSource::of($p->fresh()));
        $this->assertSame([['id' => $named->id, 'label' => 'Колір: а']], RentalChoiceSource::variants($p->fresh(), 'uk'));
    }
}
