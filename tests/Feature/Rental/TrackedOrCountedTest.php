<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\CreateFleetUnit;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * P-107: a model is tracked unit by unit or just counted, and exactly one of "units" and
 * "entered capacity" is filled. Empty capacity is "unknown", never 0.
 */
class TrackedOrCountedTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function product(string $slug, bool $tracked, ?int $capacity = null): CatalogueProduct
    {
        return CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => $tracked, 'fleet_capacity' => $capacity]);
    }

    private function unit(CatalogueProduct $product, string $no, FleetUnitStatus $status = FleetUnitStatus::Ready): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => $no,
            'current_location_id' => $this->location->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    public function test_the_old_per_customer_column_is_gone_and_the_new_ones_are_not_named_like_it(): void
    {
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'max_quantity'));
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'tracks_units'));
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'fleet_capacity'));
    }

    public function test_a_new_model_is_counted_and_its_capacity_is_unknown_not_zero(): void
    {
        $product = CatalogueProduct::create(['slug' => 'fresh', 'servicing_days' => 1])->fresh();

        $this->assertFalse($product->tracks_units);
        $this->assertNull($product->fleet_capacity, 'unknown is NULL, not 0');
        $this->assertNull($product->capacity());
    }

    public function test_a_counted_model_keeps_the_entered_capacity_and_a_zero_stays_a_zero(): void
    {
        $this->assertSame(12, $this->product('c-12', false, 12)->fresh()->capacity());
        $this->assertSame(0, $this->product('c-0', false, 0)->fresh()->capacity(), 'a person who typed 0 said "none"');
    }

    public function test_a_tracked_model_derives_its_number_from_units_that_are_not_written_off(): void
    {
        $tent = $this->product('tracked', true);
        $this->assertNull($tent->capacity(), 'tracked, no unit entered yet: unknown, and still tracked');
        $this->assertTrue($tent->fresh()->tracks_units, 'tracking is its own flag, not "has units"');

        $this->unit($tent, 'T-1');
        $this->unit($tent, 'T-2');
        $this->unit($tent, 'T-3', FleetUnitStatus::Ready);
        $this->assertSame(3, $tent->capacity());
        $this->assertNull($tent->fresh()->fleet_capacity, 'nothing is stored for a tracked model');
    }

    public function test_a_tracked_model_refuses_an_entered_capacity_so_only_one_of_the_two_is_filled(): void
    {
        $this->expectException(RuntimeException::class);
        $this->product('both', true, 5);
    }

    public function test_the_edit_form_does_not_let_a_tracked_models_capacity_be_edited(): void
    {
        $tent = $this->product('tracked', true);

        Livewire::test(EditCatalogueProduct::class, ['record' => $tent->getRouteKey()])
            ->assertFormFieldDisabled('fleet_capacity')
            ->fillForm(['fleet_capacity' => 7])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($tent->fresh()->fleet_capacity, 'a forged value for the disabled field is not written');
    }

    public function test_the_edit_form_lets_a_counted_models_capacity_be_entered_and_cleared_to_unknown(): void
    {
        $bag = $this->product('counted', false);

        Livewire::test(EditCatalogueProduct::class, ['record' => $bag->getRouteKey()])
            ->assertFormFieldEnabled('fleet_capacity')
            ->assertSeeHtml('placeholder="невідомо"')
            ->fillForm(['fleet_capacity' => 8])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(8, $bag->fresh()->fleet_capacity);

        Livewire::test(EditCatalogueProduct::class, ['record' => $bag->getRouteKey()])
            ->fillForm(['fleet_capacity' => null])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($bag->fresh()->fleet_capacity, 'cleared means unknown, not 0');
    }

    public function test_a_unit_cannot_be_added_to_a_counted_model_even_by_a_forged_request(): void
    {
        $bag = $this->product('counted', false, 5);
        $tent = $this->product('tracked', true);

        $form = [
            'inventory_no' => 'X-1',
            'current_location_id' => $this->location->id, 'acquired_at' => '2024-05-01',
        ];

        // The button is not what protects it: the request names the model's id directly.
        Livewire::test(CreateFleetUnit::class)
            ->fillForm($form + ['catalogue_product_id' => $bag->id])
            ->call('create')
            ->assertHasFormErrors(['catalogue_product_id']);
        $this->assertSame(0, FleetUnit::query()->count(), 'nothing was written');

        // Past the form too: the model itself refuses.
        try {
            $this->unit($bag, 'X-2');
            $this->fail('a counted model must not get units');
        } catch (LogicException $e) {
            $this->assertStringContainsString('tracked unit by unit', $e->getMessage());
        }
        $this->assertSame(0, FleetUnit::query()->count());

        Livewire::test(CreateFleetUnit::class)
            ->fillForm($form + ['catalogue_product_id' => $tent->id])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame(1, FleetUnit::query()->count(), 'a tracked model takes units');
    }

    public function test_the_mode_cannot_be_switched_while_the_other_source_is_filled(): void
    {
        $bag = $this->product('counted', false, 5);
        Livewire::test(EditCatalogueProduct::class, ['record' => $bag->getRouteKey()])
            ->fillForm(['tracks_units' => true])
            ->call('save')
            ->assertHasFormErrors(['tracks_units']);
        $this->assertFalse($bag->fresh()->tracks_units);
        $this->assertSame(5, $bag->fresh()->fleet_capacity, 'the entered number is untouched');

        $tent = $this->product('tracked', true);
        $this->unit($tent, 'T-1');
        Livewire::test(EditCatalogueProduct::class, ['record' => $tent->getRouteKey()])
            ->fillForm(['tracks_units' => false])
            ->call('save')
            ->assertHasFormErrors(['tracks_units']);
        $this->assertTrue($tent->fresh()->tracks_units);
        $this->assertSame(1, $tent->fleetUnits()->count(), 'the unit is untouched');

        $this->expectException(RuntimeException::class);
        $tent->update(['tracks_units' => false]);
    }

    public function test_an_empty_counted_model_can_become_tracked_and_back(): void
    {
        $bag = $this->product('flip', false);

        $bag->update(['tracks_units' => true]);
        $this->assertTrue($bag->fresh()->tracks_units);
        $this->unit($bag, 'F-1');

        $empty = $this->product('flip2', true);
        $empty->update(['tracks_units' => false, 'fleet_capacity' => 4]);
        $this->assertSame(4, $empty->fresh()->capacity());
    }

    public function test_a_model_with_entered_capacity_switches_to_tracked_in_one_save_after_clearing_the_field(): void
    {
        $bag = $this->product('p120', false, 2);

        Livewire::test(EditCatalogueProduct::class, ['record' => $bag->getRouteKey()])
            ->fillForm(['fleet_capacity' => null, 'tracks_units' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $bag->fresh();
        $this->assertTrue($fresh->tracks_units);
        $this->assertNull($fresh->fleet_capacity, 'the stored number does not linger unseen');
    }

    public function test_an_uncleared_capacity_still_blocks_the_switch_with_the_same_message(): void
    {
        $bag = $this->product('p120-kept', false, 2);

        Livewire::test(EditCatalogueProduct::class, ['record' => $bag->getRouteKey()])
            ->fillForm(['tracks_units' => true])
            ->call('save')
            ->assertHasFormErrors(['tracks_units'])
            ->assertSee('Спершу очистіть введену місткість: у режимі «стежимо» кількість береться з одиниць.');

        $this->assertFalse($bag->fresh()->tracks_units);
        $this->assertSame(2, $bag->fresh()->fleet_capacity);
    }

    public function test_a_zero_capacity_is_an_entered_number_and_blocks_the_switch_too(): void
    {
        $bag = $this->product('p120-zero', false, 0);

        Livewire::test(EditCatalogueProduct::class, ['record' => $bag->getRouteKey()])
            ->fillForm(['fleet_capacity' => 0, 'tracks_units' => true])
            ->call('save')
            ->assertHasFormErrors(['tracks_units'])
            ->assertSee('Спершу очистіть введену місткість: у режимі «стежимо» кількість береться з одиниць.');

        $this->assertFalse($bag->fresh()->tracks_units);
        $this->assertSame(0, $bag->fresh()->fleet_capacity);
    }

    public function test_the_hint_with_no_units_says_so_and_does_not_quote_the_stored_capacity(): void
    {
        $bag = $this->product('p120-hint', false, 2);

        Livewire::test(EditCatalogueProduct::class, ['record' => $bag->getRouteKey()])
            ->fillForm(['tracks_units' => true])
            ->assertSeeHtml('placeholder="рахується з одиниць: їх ще не заведено, невідомо"')
            ->assertDontSeeHtml('placeholder="рахується з одиниць: 2"');
    }

    public function test_the_hint_of_a_tracked_model_with_units_counts_them(): void
    {
        $tent = $this->product('p120-units', true);
        $this->unit($tent, 'U-1');
        $this->unit($tent, 'U-2');

        Livewire::test(EditCatalogueProduct::class, ['record' => $tent->getRouteKey()])
            ->assertSeeHtml('placeholder="рахується з одиниць: 2"');
    }
}
