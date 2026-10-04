<?php

namespace Tests\Feature\Rental\Filament;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\CreateFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Fleet\HistoricalPeak;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-101: the fleet register. A person creates, edits and writes off units; the
 * historical peak is a hint and creates nothing.
 */
class FleetUnitResourceTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private Location $location;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function product(string $slug = 'tent-a'): CatalogueProduct
    {
        return CatalogueProduct::firstOrCreate(['slug' => $slug], ['servicing_days' => 1, 'tracks_units' => true]);
    }

    private function booking(?CatalogueProduct $product, string $from, string $to, int $quantity, BookingStatus $status = BookingStatus::Returned): void
    {
        RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => $product?->id,
            'quantity' => $quantity, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function unit(CatalogueProduct $product, string $inventoryNo = 'T-1', ?string $size = null): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => $inventoryNo, 'size' => $size,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function formData(CatalogueProduct $product, array $overrides = []): array
    {
        return array_merge([
            'catalogue_product_id' => $product->id,
            'inventory_no' => 'T-1',
            'size' => 'L',
            'current_location_id' => $this->location->id,
            'acquired_at' => '2024-05-01',
        ], $overrides);
    }

    public function test_a_unit_is_created_as_ready(): void
    {
        $product = $this->product();

        Livewire::test(CreateFleetUnit::class)
            ->fillForm($this->formData($product))
            ->call('create')
            ->assertHasNoFormErrors();

        $unit = FleetUnit::sole();
        $this->assertSame('T-1', $unit->inventory_no);
        $this->assertSame('L', $unit->size);
        $this->assertSame(FleetUnitStatus::Ready, $unit->status);
        $this->assertSame($this->location->id, $unit->current_location_id);
    }

    public function test_a_unit_without_an_acquired_date_is_stored_with_null_not_today(): void
    {
        $product = $this->product();
        $data = $this->formData($product);
        unset($data['acquired_at']);

        Livewire::test(CreateFleetUnit::class)
            ->fillForm($data + ['acquired_at' => null])
            ->call('create')
            ->assertHasNoFormErrors();

        $unit = FleetUnit::sole();
        $this->assertNull($unit->acquired_at, 'unknown stays empty, it is not substituted');
        $this->assertNull(DB::table('fleet_units')->where('id', $unit->id)->value('acquired_at'));

        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->fillForm(['condition_note' => 'x'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($unit->fresh()->acquired_at, 'saving another field does not invent a date');
    }

    public function test_a_unit_without_a_size_is_stored_with_null_not_a_placeholder(): void
    {
        $product = $this->product();

        Livewire::test(CreateFleetUnit::class)
            ->fillForm($this->formData($product, ['size' => '']))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(FleetUnit::sole()->size);
    }

    public function test_a_unit_is_edited(): void
    {
        $product = $this->product();
        $unit = $this->unit($product, 'T-1', 'M');

        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->fillForm(['inventory_no' => 'T-1B', 'size' => 'XL', 'condition_note' => 'заплатка'])
            ->call('save')
            ->assertHasNoFormErrors();

        $unit->refresh();
        $this->assertSame('T-1B', $unit->inventory_no);
        $this->assertSame('XL', $unit->size);
        $this->assertSame('заплатка', $unit->condition_note);
        $this->assertSame(FleetUnitStatus::Ready, $unit->status, 'editing does not touch the status');
        $this->assertSame($product->id, $unit->catalogue_product_id, 'the model is not changed by an edit');
    }

    public function test_a_unit_is_written_off_from_the_table(): void
    {
        $unit = $this->unit($this->product());

        Livewire::test(ListFleetUnits::class)
            ->callAction(TestAction::make('writeOff')->table($unit))
            ->assertHasNoActionErrors();

        $this->assertSame(FleetUnitStatus::WrittenOff, $unit->refresh()->status);
    }

    public function test_a_unit_is_written_off_from_the_edit_page_and_the_action_then_disappears(): void
    {
        $unit = $this->unit($this->product());

        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->callAction('writeOff')
            ->assertHasNoActionErrors();

        $this->assertSame(FleetUnitStatus::WrittenOff, $unit->refresh()->status);

        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->assertActionHidden('writeOff');
    }

    public function test_opening_the_screen_creates_nothing_even_with_history(): void
    {
        $product = $this->product();
        $this->booking($product, '2024-07-01', '2024-07-03', 6);

        $this->get(FleetUnitResource::getUrl('index'))->assertOk();
        $this->get(FleetUnitResource::getUrl('create'))->assertOk();
        Livewire::test(ListFleetUnits::class)->assertCountTableRecords(0);
        Livewire::test(CreateFleetUnit::class)->fillForm(['catalogue_product_id' => $product->id]);

        $this->assertSame(0, FleetUnit::count());
    }

    public function test_without_a_role_the_screen_is_closed_and_nothing_is_saved(): void
    {
        $product = $this->product();
        $unit = $this->unit($product);

        $this->actingAs(User::factory()->staff()->create());
        $this->get(FleetUnitResource::getUrl('index'))->assertForbidden();
        $this->get(FleetUnitResource::getUrl('create'))->assertForbidden();
        $this->get(FleetUnitResource::getUrl('edit', ['record' => $unit]))->assertForbidden();
        $this->assertFalse(FleetUnitResource::canViewAny());

        Livewire::test(CreateFleetUnit::class)->assertForbidden();
        $this->assertSame(1, FleetUnit::count(), 'nothing was created');

        $this->actingAs(User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]));
        $this->get(FleetUnitResource::getUrl('index'))->assertForbidden();
    }

    public function test_with_the_full_access_role_the_screen_opens(): void
    {
        $unit = $this->unit($this->product());

        $this->get(FleetUnitResource::getUrl('index'))->assertOk();
        $this->get(FleetUnitResource::getUrl('create'))->assertOk();
        $this->get(FleetUnitResource::getUrl('edit', ['record' => $unit]))->assertOk();
        $this->assertTrue(FleetUnitResource::canViewAny());
    }

    public function test_the_inventory_number_is_unique_within_a_model(): void
    {
        $product = $this->product();
        $this->unit($product, 'T-1');

        Livewire::test(CreateFleetUnit::class)
            ->fillForm($this->formData($product, ['inventory_no' => 'T-1']))
            ->call('create')
            ->assertHasFormErrors(['inventory_no' => 'unique']);

        $this->assertSame(1, FleetUnit::count());
    }

    public function test_the_inventory_number_stays_unique_across_models_as_the_schema_demands(): void
    {
        $this->unit($this->product('tent-a'), 'T-1');

        Livewire::test(CreateFleetUnit::class)
            ->fillForm($this->formData($this->product('jacket-b'), ['inventory_no' => 'T-1']))
            ->call('create')
            ->assertHasFormErrors(['inventory_no' => 'unique']);
    }

    public function test_editing_a_unit_keeps_its_own_number_without_a_unique_error(): void
    {
        $unit = $this->unit($this->product(), 'T-1');

        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->fillForm(['size' => 'S'])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_an_empty_inventory_number_is_not_accepted(): void
    {
        $product = $this->product();

        foreach (['', '   '] as $empty) {
            Livewire::test(CreateFleetUnit::class)
                ->fillForm($this->formData($product, ['inventory_no' => $empty]))
                ->call('create')
                ->assertHasFormErrors(['inventory_no' => 'required']);
        }

        $this->assertSame(0, FleetUnit::count());
    }

    public function test_the_peak_is_the_most_booked_at_once_on_one_day(): void
    {
        $tent = $this->product('tent-a');
        $other = $this->product('jacket-b');

        $this->booking($tent, '2024-07-01', '2024-07-05', 2);
        $this->booking($tent, '2024-07-05', '2024-07-08', 3);
        $this->booking($tent, '2024-07-06', '2024-07-07', 1);
        $this->booking($tent, '2024-08-01', '2024-08-02', 4);
        $this->booking($other, '2024-07-01', '2024-07-01', 1);

        $peaks = (new HistoricalPeak)->all();

        $this->assertSame(5, $peaks[$tent->id], 'both ends inclusive: 2 + 3 on 07-05, but 3 + 1 on 07-06, and 4 alone in August');
        $this->assertSame(1, $peaks[$other->id]);
    }

    public function test_bookings_starting_on_the_same_day_are_each_counted_once(): void
    {
        $tent = $this->product();

        $this->booking($tent, '2024-07-01', '2024-07-03', 2);
        $this->booking($tent, '2024-07-01', '2024-07-02', 3);
        $this->booking($tent, '2024-07-01', '2024-07-05', 4);

        $this->assertSame([$tent->id => 9], (new HistoricalPeak)->all());
    }

    public function test_the_peak_ignores_cancelled_bookings_and_bookings_without_a_model(): void
    {
        $tent = $this->product();

        $this->booking($tent, '2024-07-01', '2024-07-03', 2);
        $this->booking($tent, '2024-07-01', '2024-07-03', 9, BookingStatus::Cancelled);
        $this->booking(null, '2024-07-01', '2024-07-03', 7);

        $peaks = (new HistoricalPeak)->all();

        $this->assertSame([$tent->id => 2], $peaks);
    }

    public function test_the_hint_is_shown_next_to_the_model_in_the_form_and_in_the_list(): void
    {
        $product = $this->product();
        $this->booking($product, '2024-07-01', '2024-07-03', 6);
        $unit = $this->unit($product);

        Livewire::test(CreateFleetUnit::class)
            ->fillForm(['catalogue_product_id' => $product->id])
            ->assertSee('в історії до 6 од.')
            ->assertSee('Це підказка, а не наявність');

        Livewire::test(ListFleetUnits::class)
            ->assertTableColumnStateSet('peak', 6, $unit);

        $this->assertSame(1, FleetUnit::count(), 'the hint of 6 created no unit');
    }

    /**
     * P-117: the messages of the open list travel in the select's JS config, so they are read
     * from the rendered component, not from the helper text under the field.
     */
    private function renderedCreateForm(): string
    {
        return Livewire::test(CreateFleetUnit::class)->html();
    }

    public function test_with_no_tracked_model_at_all_the_open_list_says_so_and_names_the_card(): void
    {
        CatalogueProduct::create(['slug' => 'kestrel', 'servicing_days' => 1, 'tracks_units' => false]);

        $html = $this->renderedCreateForm();

        $this->assertSame(2, substr_count($html, $this->js(FleetUnitResource::NO_TRACKED_MODELS)), 'both the no-options and the no-search-results message');
        $this->assertStringContainsString('на картці товару', FleetUnitResource::NO_TRACKED_MODELS);
        $this->assertStringContainsString('стежимо поштучно', FleetUnitResource::NO_TRACKED_MODELS);
        $this->assertStringNotContainsString($this->js(__('filament-forms::components.select.no_search_results_message')), $html);
        $this->assertStringContainsString('Лише моделі, за якими стежимо поштучно', $html, 'the hint under the field stays');
    }

    public function test_with_tracked_models_a_query_that_matches_none_keeps_the_plain_no_results_message(): void
    {
        $this->product('kestrel');

        $html = $this->renderedCreateForm();

        $this->assertStringContainsString($this->js(__('filament-forms::components.select.no_search_results_message')), $html);
        $this->assertStringNotContainsString($this->js(FleetUnitResource::NO_TRACKED_MODELS), $html);
    }

    public function test_with_tracked_models_the_list_offers_them_and_the_label_carries_the_name(): void
    {
        $product = $this->product('kestrel');
        CatalogueProduct::create(['slug' => 'counted', 'servicing_days' => 1, 'tracks_units' => false]);

        $form = Livewire::test(CreateFleetUnit::class)->assertFormExists()->instance()->form;
        $field = $form->getComponent('catalogue_product_id');

        $this->assertSame([$product->id], array_keys($field->getOptions()));
        $this->assertStringContainsString('kestrel', $field->getOptions()[$product->id], 'static options are filtered by the browser by label, so the typed text matches this one');
    }

    public function test_an_untracked_model_is_refused_on_save_by_a_forged_request(): void
    {
        $counted = CatalogueProduct::create(['slug' => 'counted', 'servicing_days' => 1, 'tracks_units' => false]);

        Livewire::test(CreateFleetUnit::class)
            ->fillForm($this->formData($counted))
            ->call('create')
            ->assertHasFormErrors(['catalogue_product_id']);

        $this->assertSame(0, FleetUnit::count());
    }

    private function js(string $text): string
    {
        return trim(json_encode($text, JSON_UNESCAPED_UNICODE), '"');
    }
}
