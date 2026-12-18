<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\CreateFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-545 (owner 29.10): when the list offers exactly one variant and the field is empty, it stands in the
 * field at once - in the FORM only. Nothing is written until the person saves.
 */
class FleetUnitSoleVariantTest extends TestCase
{
    use RefreshDatabase;

    private Location $depot;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        $this->depot = Location::create(['code' => 'p545', 'name' => 'P545', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function product(string $slug, int $usedRows): array
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => true]);
        $variants = [];
        for ($i = 1; $i <= $usedRows; $i++) {
            $v = CatalogueProductVariant::create(['catalogue_product_id' => $p->id, 'condition' => 'used', 'is_available' => true, 'sort' => $i, 'article' => $slug.'-'.$i]);
            $v->translations()->create(['locale' => 'uk', 'name' => 'Рядок '.$slug.' '.$i]);
            $variants[] = $v;
        }

        return [$p, $variants];
    }

    private function unit(CatalogueProduct $p, ?CatalogueProductVariant $v, string $no, FleetUnitStatus $status = FleetUnitStatus::Ready): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $p->id, 'inventory_no' => $p->slug.'-'.$no, 'catalogue_product_variant_id' => $v?->id,
            'current_location_id' => $this->depot->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    public function test_on_create_the_only_variant_stands_in_the_field_once_the_model_is_picked(): void
    {
        [$p, [$v]] = $this->product('p545-one', 1);

        Livewire::test(CreateFleetUnit::class)
            ->assertSet('data.catalogue_product_variant_id', null)
            ->fillForm(['catalogue_product_id' => $p->id])
            ->assertSet('data.catalogue_product_variant_id', $v->id);
    }

    public function test_on_edit_the_only_variant_stands_in_the_field_and_the_record_is_not_touched_by_opening(): void
    {
        [$p, [$v]] = $this->product('p545-edit', 1);
        $unit = $this->unit($p, null, 'u1');
        $before = DB::table('fleet_units')->where('id', $unit->id)->first();
        $writes = 0;
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $q->sql)) {
                $writes++;
            }
        });

        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->assertSet('data.catalogue_product_variant_id', $v->id);

        $this->get(FleetUnitResource::getUrl('edit', ['record' => $unit]))->assertOk();

        $this->assertSame(0, $writes, 'opening the screen issued no write at all');
        $this->assertEquals($before, DB::table('fleet_units')->where('id', $unit->id)->first(), 'the row is as it was');
        $this->assertNull($unit->fresh()->catalogue_product_variant_id);
    }

    public function test_saving_is_what_writes_it(): void
    {
        [$p, [$v]] = $this->product('p545-save', 1);
        $unit = $this->unit($p, null, 'u1');

        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])->call('save')->assertHasNoFormErrors();

        $this->assertSame($v->id, $unit->fresh()->catalogue_product_variant_id);
    }

    public function test_a_named_variant_is_not_overwritten(): void
    {
        [$p, [$a]] = $this->product('p545-named', 1);
        $new = CatalogueProductVariant::create(['catalogue_product_id' => $p->id, 'condition' => 'new', 'is_available' => true, 'sort' => 9]);
        $new->translations()->create(['locale' => 'uk', 'name' => 'новий']);
        $unit = $this->unit($p, $new, 'u1'); // names a NEW row, so the sole used row is not what it holds

        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->assertSet('data.catalogue_product_variant_id', $new->id)
            ->assertNotSet('data.catalogue_product_variant_id', $a->id);
    }

    public function test_two_or_more_variants_leave_the_choice_to_the_person(): void
    {
        [$p] = $this->product('p545-two', 2);
        $unit = $this->unit($p, null, 'u1');

        Livewire::test(CreateFleetUnit::class)
            ->fillForm(['catalogue_product_id' => $p->id])
            ->assertSet('data.catalogue_product_variant_id', null);
        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->assertSet('data.catalogue_product_variant_id', null);
    }

    public function test_no_used_row_keeps_the_field_empty_and_the_placeholder_is_not_a_value(): void
    {
        [$p] = $this->product('p545-none', 0);
        $unit = $this->unit($p, null, 'u1');

        $this->assertNull(FleetUnitResource::soleVariantOf($p->id));
        $this->assertNull(FleetUnitResource::soleVariantOf(0));
        Livewire::test(CreateFleetUnit::class)->fillForm(['catalogue_product_id' => $p->id])
            ->assertSet('data.catalogue_product_variant_id', null);
        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->assertSet('data.catalogue_product_variant_id', null);
    }

    public function test_changing_the_model_on_create_replaces_the_variant_of_the_previous_one(): void
    {
        [$one, [$v]] = $this->product('p545-sw1', 1);
        [$two] = $this->product('p545-sw2', 2);

        Livewire::test(CreateFleetUnit::class)
            ->fillForm(['catalogue_product_id' => $one->id])
            ->assertSet('data.catalogue_product_variant_id', $v->id)
            ->fillForm(['catalogue_product_id' => $two->id])
            ->assertSet('data.catalogue_product_variant_id', null);
    }

    public function test_one_row_and_three_units_are_said_beside_the_field(): void
    {
        [$p, [$v]] = $this->product('p545-three', 1);
        $this->unit($p, $v, 'u1');
        $this->unit($p, $v, 'u2');
        $this->unit($p, $v, 'u3');
        $this->unit($p, $v, 'gone', FleetUnitStatus::WrittenOff); // not alive: not counted

        $this->assertSame('У цього товару б/в-рядків: 1, живих одиниць у парку: 3.', FleetUnitResource::sharingSentence($p->id));
        $this->assertSame('', FleetUnitResource::sharingSentence(0));

        Livewire::test(CreateFleetUnit::class)
            ->fillForm(['catalogue_product_id' => $p->id])
            ->assertSee('У цього товару б/в-рядків: 1, живих одиниць у парку: 3.');

        $this->get(FleetUnitResource::getUrl('edit', ['record' => FleetUnit::where('inventory_no', 'p545-three-u1')->first()]))
            ->assertOk()->assertSee('У цього товару б/в-рядків: 1, живих одиниць у парку: 3.', false);
    }
}
