<?php

namespace Tests\Feature\Rental\Filament;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Rental\Actions\TransitionUnit;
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
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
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

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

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

    private function unit(CatalogueProduct $product, string $inventoryNo = 'T-1'): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => $inventoryNo,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function formData(CatalogueProduct $product, array $overrides = []): array
    {
        return array_merge([
            'catalogue_product_id' => $product->id,
            'inventory_no' => 'T-1',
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

    /**
     * P-544: the size note duplicated the variant and is gone from the create form, the edit form and the
     * list; the condition note stays. Real requests, read as text; the third assertion in each pair is the
     * other direction (the field that must stay is there), so a screen emptied by mistake does not pass.
     */
    public function test_the_size_note_is_on_no_screen_and_the_condition_note_is_on_the_forms(): void
    {
        $unit = $this->unit($this->product(), 'T-1');

        $create = $this->get(FleetUnitResource::getUrl('create'))->assertOk()->getContent();
        $edit = $this->get(FleetUnitResource::getUrl('edit', ['record' => $unit]))->assertOk()->getContent();
        $list = $this->get(FleetUnitResource::getUrl('index'))->assertOk()->getContent();

        foreach (['create' => $create, 'edit' => $edit] as $name => $html) {
            $this->assertStringNotContainsString('Розмір (нотатка обліку)', $html, "{$name}: the size note is gone");
            $this->assertStringNotContainsString('data.size', $html, "{$name}: no size field in the form state");
            $this->assertStringContainsString('Примітка про стан', $html, "{$name}: the condition note stays");
            $this->assertStringContainsString('Варіант', $html, "{$name}: the variant stays");
        }
        $this->assertStringNotContainsString('Розмір', $list, 'the list has no size column');
        $this->assertStringContainsString('Інв. номер', $list);
        $this->assertStringContainsString('Варіант', $list);
        $this->assertFalse(Schema::hasColumn('fleet_units', 'size'));
    }

    public function test_a_unit_is_edited(): void
    {
        $product = $this->product();
        $unit = $this->unit($product, 'T-1');

        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->fillForm(['inventory_no' => 'T-1B', 'condition_note' => 'заплатка'])
            ->call('save')
            ->assertHasNoFormErrors();

        $unit->refresh();
        $this->assertSame('T-1B', $unit->inventory_no);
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
            ->fillForm(['condition_note' => 'S'])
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
        $this->unit($product);

        Livewire::test(CreateFleetUnit::class)
            ->fillForm(['catalogue_product_id' => $product->id])
            ->assertSee('в історії до 6 од.')
            ->assertSee('Це підказка, а не наявність');

        Livewire::test(ListFleetUnits::class)
            ->assertSee('В історії до 6 од.');

        $this->assertSame(1, FleetUnit::count(), 'the hint of 6 created no unit');
    }

    /** P-160: translations for the heading and the order by name. */
    private function named(string $slug, string $name, string $locale = 'ru'): CatalogueProduct
    {
        $product = $this->product($slug);
        $product->translations()->create(['locale' => $locale, 'name' => $name]);

        return $product;
    }

    private function listHtml(): string
    {
        return Livewire::test(ListFleetUnits::class)->html();
    }

    public function test_the_list_is_grouped_by_model_and_the_heading_carries_the_unit_count(): void
    {
        $tent = $this->named('tent-a', 'Палатка Омега');
        $this->unit($tent, 'T-1');
        $this->unit($tent, 'T-2');
        $this->unit($tent, 'T-3');
        $this->unit($this->named('lair', 'Лайр'), 'L-1');

        $html = $this->listHtml();

        $this->assertStringContainsString('Палатка Омега — в парку 3 од.', $html);
        $this->assertStringContainsString('Лайр — в парку 1 од.', $html);
        $this->assertSame(1, substr_count($html, 'Палатка Омега'), 'the model name stands once, in the heading, not in every row');
    }

    public function test_a_model_with_one_unit_gets_a_heading_like_any_other(): void
    {
        $this->unit($this->named('lair', 'Лайр'), 'L-1');

        $html = $this->listHtml();

        $this->assertStringContainsString('Лайр — в парку 1 од.', $html);
        $this->assertStringContainsString('L-1', $html);
    }

    public function test_the_values_of_the_model_are_not_columns_of_the_row_and_stand_once_in_the_heading(): void
    {
        $tent = $this->named('tent-a', 'Палатка Омега');
        $this->booking($tent, '2024-07-01', '2024-07-03', 6);
        $this->unit($tent, 'T-1');
        $this->unit($tent, 'T-2');

        $component = Livewire::test(ListFleetUnits::class);
        $table = $component->instance()->getTable();

        $this->assertNull($table->getColumn('product'));
        $this->assertNull($table->getColumn('peak'));
        $this->assertNotNull($table->getColumn('inventory_no'));
        $this->assertSame(1, substr_count($component->html(), 'В історії до 6 од.'), 'once for two units, not once per row');
    }

    public function test_the_rows_are_visible_without_expanding_anything(): void
    {
        $tent = $this->named('tent-a', 'Палатка Омега');
        $this->unit($tent, 'T-1');
        $this->unit($this->named('lair', 'Лайр'), 'L-1');

        $group = FleetUnitResource::modelGroup();
        $this->assertFalse($group->isCollapsible(), 'nothing is hidden behind a click');

        $this->get(FleetUnitResource::getUrl('index'))
            ->assertOk()
            ->assertSee('T-1')
            ->assertSee('L-1')
            ->assertSee('Палатка Омега — в парку 1 од.');
    }

    public function test_the_groups_stand_in_the_order_of_the_model_name_not_of_the_id(): void
    {
        $this->unit($this->named('z', 'Яр'), 'Z-1');
        $this->unit($this->named('a', 'Арка'), 'A-1');
        $this->unit($this->product('no-name'), 'N-1');

        $html = $this->listHtml();
        $this->assertLessThan(strpos($html, 'Яр'), strpos($html, 'Арка'));
        $this->assertLessThan(strpos($html, 'Яр'), strpos($html, 'no-name'), 'a model without a name falls back to its slug in the same order');
    }

    public function test_the_search_by_inventory_number_still_finds_the_unit(): void
    {
        $tent = $this->named('tent-a', 'Палатка Омега');
        $one = $this->unit($tent, 'T-1');
        $two = $this->unit($tent, 'T-2');
        $other = $this->unit($this->named('lair', 'Лайр'), 'L-77');

        Livewire::test(ListFleetUnits::class)
            ->searchTable('L-77')
            ->assertCanSeeTableRecords([$other])
            ->assertCanNotSeeTableRecords([$one, $two]);
    }

    public function test_the_row_actions_are_still_in_the_row_and_work(): void
    {
        $unit = $this->unit($this->named('tent-a', 'Палатка Омега'));

        Livewire::test(ListFleetUnits::class)
            ->assertTableActionVisible('edit', $unit)
            ->assertTableActionVisible('inspect', $unit)
            ->assertTableActionVisible('writeOff', $unit)
            ->callAction(TestAction::make('inspect')->table($unit), ['result' => 'repair', 'note' => 'шов'])
            ->assertHasNoActionErrors();

        $this->assertSame(FleetUnitStatus::Repair, $unit->refresh()->status);
    }

    /**
     * P-161: under a search the number stays the model's, so the heading must say what it is
     * counted over. The old form "— N од." with nothing between reads as "found N".
     */
    public function test_under_a_search_the_heading_says_the_number_is_of_the_park_not_of_the_found(): void
    {
        $tent = $this->named('tent-a', 'Палатка Омега');
        foreach (range(1, 5) as $i) {
            $this->unit($tent, "T-{$i}");
        }

        $component = Livewire::test(ListFleetUnits::class)->searchTable('T-3');
        $html = $component->html();

        $this->assertStringContainsString('Палатка Омега — в парку 5 од.', $html);
        $this->assertStringNotContainsString('Палатка Омега — 5 од.', $html);
        $this->assertDoesNotMatchRegularExpression('/Омега\s*—\s*\d+\s*од\./u', $html, 'a bare "— N од." reads as a count of the found');
        $this->assertSame(1, substr_count($html, 'Палатка Омега'), 'one row, one heading');
    }

    /** P-161: a written-off unit is not in the park, so it is not in the heading number. */
    public function test_a_written_off_unit_is_not_counted_in_the_park(): void
    {
        $tent = $this->named('tent-a', 'Палатка Омега');
        $this->unit($tent, 'T-1');
        $this->unit($tent, 'T-2');
        app(TransitionUnit::class)($this->unit($tent, 'T-3'), FleetUnitStatus::WrittenOff, auth()->user());

        $html = $this->listHtml();

        $this->assertStringContainsString('Палатка Омега — в парку 2 од.', $html);
        $this->assertStringNotContainsString('в парку 3 од.', $html);
        $this->assertStringContainsString('T-3', $html, 'the written-off row itself is still listed');
    }

    /**
     * P-172: "in the park" is everything owned except the written off. Each state is pinned on its
     * own, so that dropping one from the count reddens exactly its case. The model holds a single
     * unit, so no other state can mask the one under test; the row keeps the heading alive even
     * when the number is 0.
     *
     * @return array<string, array{string, int}>
     */
    public static function parkStates(): array
    {
        return [
            'ready counts' => ['ready', 1],
            'cleaning counts' => ['cleaning', 1],
            'recompleting counts' => ['recompleting', 1],
            'repair counts' => ['repair', 1],
            'written_off does not count' => ['written_off', 0],
        ];
    }

    #[DataProvider('parkStates')]
    public function test_the_park_number_counts_a_unit_by_its_state(string $status, int $expected): void
    {
        $tent = $this->named('tent-a', 'Палатка Омега');
        $unit = $this->unit($tent, 'T-1');
        DB::table('fleet_units')->where('id', $unit->id)->update(['status' => $status]);

        $this->assertStringContainsString("Палатка Омега — в парку {$expected} од.", $this->listHtml());
    }

    /**
     * P-161: a group that crosses the page boundary prints its heading on both pages, each over
     * its own part of the rows, and both say the model's number. This names the behaviour; it
     * does not call it right.
     */
    public function test_a_group_cut_by_the_page_boundary_has_a_heading_on_each_page_with_the_same_park_number(): void
    {
        $tent = $this->named('tent-a', 'Палатка Омега');
        $rows = [];
        foreach (range(1, 55) as $i) {
            $rows[] = [
                'catalogue_product_id' => $tent->id, 'inventory_no' => sprintf('T-%03d', $i),
                'current_location_id' => $this->location->id, 'status' => 'ready', 'acquired_at' => '2024-05-01',
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        FleetUnit::insert($rows);

        $first = Livewire::test(ListFleetUnits::class);
        $this->assertSame(1, substr_count($first->html(), 'Палатка Омега — в парку 55 од.'));
        $this->assertStringContainsString('T-050', $first->html());
        $this->assertStringNotContainsString('T-051', $first->html());

        $second = $first->call('gotoPage', 2, 'page');
        $this->assertSame(1, substr_count($second->html(), 'Палатка Омега — в парку 55 од.'), 'the heading is repeated on page 2 with the same number');
        $this->assertStringContainsString('T-055', $second->html());
        $this->assertStringNotContainsString('T-050', $second->html());
    }

    /**
     * P-161: the queries of the open list, with the new filter in the count. Printed to stderr:
     * 7 with grouping before and after the card (the filter rides the same single aggregate).
     *
     * P-541 raised the ceiling to 8, and declares why: the «Варіант» column tells its label apart from the
     * other USED variants of the same product, so the page loads them once as `product.usedVariants` - ONE
     * query for the page instead of one (two, with the translations) per row. Measured 28.10 with the eager
     * load dropped: 3 units took 14 queries and 12 units took 32. The eighth query is paid even when no unit
     * names a variant, as in this fixture; that is the price of the count not depending on the rows, and
     * {@see FleetUnitVariantSelectTest::test_the_column_does_not_ask_a_query_per_row()} holds the other half.
     */
    public function test_the_open_list_keeps_its_query_count_with_the_park_count(): void
    {
        $this->unit($this->named('m0', 'Модель 0'), 'U-0');
        $this->unit($this->named('m1', 'Модель 1'), 'U-1');
        app()->forgetInstance(HistoricalPeak::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListFleetUnits::class);
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        fwrite(STDERR, "\nP161 queries: {$n}\n");
        $this->assertLessThanOrEqual(8, $n);
    }

    /**
     * P-160: the number of queries does not depend on the number of groups. The first
     * number is the list with 2 models, the second with 9; both are printed to stderr.
     */
    public function test_the_query_count_does_not_grow_with_the_number_of_models(): void
    {
        $measure = function (): int {
            app()->forgetInstance(HistoricalPeak::class);
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListFleetUnits::class);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->unit($this->named('m0', 'Модель 0'), 'U-0');
        $this->unit($this->named('m1', 'Модель 1'), 'U-1');
        $few = $measure();

        foreach (range(2, 9) as $i) {
            $this->unit($this->named("m{$i}", "Модель {$i}"), "U-{$i}");
        }
        $many = $measure();

        fwrite(STDERR, "\nP160 queries: 2 models={$few}, 9 models={$many}\n");
        $this->assertSame($few, $many, 'no query per group');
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
