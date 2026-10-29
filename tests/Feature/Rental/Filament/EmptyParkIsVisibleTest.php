<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-539: the list of products says where the park is empty. Three states on three products - the park is read,
 * the park has units that name no variant, the park has no unit at all - a number of units that the QUERY brings,
 * and a filter that leaves only the products with no unit.
 */
class EmptyParkIsVisibleTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private Location $depot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->depot = Location::create(['code' => 'p539', 'name' => 'P539', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
    }

    /** @param list<array{0: bool, 1?: FleetUnitStatus}> $units [names its variant, status] */
    private function withUnits(string $slug, array $units): CatalogueProduct
    {
        $product = $this->product($slug);
        $product->update(['tracks_units' => true]);
        $variant = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 1000, 'is_available' => true, 'sort' => 0]);
        // P-556: a variant that a unit "names" must itself have a label, else the unit names nothing readable.
        $variant->translations()->create(['locale' => 'uk', 'name' => 'Колір: а']);
        foreach ($units as $n => $unit) {
            FleetUnit::create([
                'catalogue_product_id' => $product->id, 'inventory_no' => $slug.'-'.$n,
                'catalogue_product_variant_id' => $unit[0] ? $variant->id : null,
                'current_location_id' => $this->depot->id, 'status' => $unit[1] ?? FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
            ]);
        }

        return $product->fresh();
    }

    /** @return array{0: CatalogueProduct, 1: CatalogueProduct, 2: CatalogueProduct} */
    private function threeStates(): array
    {
        return [
            $this->withUnits('p539-park', [[true], [true]]),
            $this->withUnits('p539-unnamed', [[false], [false], [false, FleetUnitStatus::WrittenOff]]),
            $this->withUnits('p539-empty', []),
        ];
    }

    public function test_the_three_states_and_the_number_of_units_are_told_apart(): void
    {
        [$park, $unnamed, $empty] = $this->threeStates();
        $this->actingAs(User::factory()->fullAccess()->create());

        $page = Livewire::test(ListCatalogueProducts::class);
        $table = $page->instance()->getTable();
        $word = fn (CatalogueProduct $p): string => $table->getColumn('choice_source')->record($page->instance()->getTableRecords()->firstWhere('id', $p->id))->getState();
        $count = fn (CatalogueProduct $p) => $table->getColumn('live_units_count')->record($page->instance()->getTableRecords()->firstWhere('id', $p->id))->getState();

        $this->assertSame('Парк', $word($park));
        $this->assertSame('Варіант не названо', $word($unnamed));
        $this->assertSame('Парку немає', $word($empty));
        $this->assertEquals([2, 2, 0], [$count($park), $count($unnamed), $count($empty)], 'written-off units are not counted: the park is without them');
    }

    public function test_the_number_is_visible_without_the_column_menu(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $table = Livewire::test(ListCatalogueProducts::class)->instance()->getTable();

        foreach (['live_units_count', 'choice_source'] as $name) {
            $this->assertFalse($table->getColumn($name)->isToggledHiddenByDefault(), $name.' is shown by default');
        }
    }

    public function test_the_filter_leaves_only_products_without_a_single_unit(): void
    {
        [$park, $unnamed, $empty] = $this->threeStates();
        $onlyWrittenOff = $this->withUnits('p539-gone', [[true, FleetUnitStatus::WrittenOff]]);
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('no_units', true)
            ->assertCanSeeTableRecords([$empty, $onlyWrittenOff])
            ->assertCanNotSeeTableRecords([$park, $unnamed])
            ->removeTableFilter('no_units')
            ->assertCanSeeTableRecords([$park, $unnamed, $empty]);
    }

    public function test_the_number_comes_from_a_query_so_the_queries_do_not_grow_with_rows(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $this->threeStates();
        $measure = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListCatalogueProducts::class);

            return count(DB::getQueryLog());
        };
        $measure();
        $few = $measure();
        for ($i = 0; $i < 6; $i++) {
            $this->withUnits('p539-more-'.$i, [[true], [false]]);
        }

        $this->assertSame($few, $measure());
    }

    public function test_a_real_request_shows_the_words_and_the_filter(): void
    {
        $this->threeStates();
        $user = User::factory()->fullAccess()->create();

        $html = $this->actingAs($user)->get(CatalogueProductResource::getUrl('index'))->assertOk()->getContent();
        foreach (['Одиниць', 'Перелік з', 'Парк', 'Варіант не названо', 'Парку немає', 'Парку немає: жодної одиниці'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }
}
