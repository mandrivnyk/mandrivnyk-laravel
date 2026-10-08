<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\ModelCapacityScreen;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-145: the capacity of counted models entered as a list. The rules that carry it: the peak is a
 * hint and never a value, empty writes nothing, 0 is its own statement, and a model tracked unit
 * by unit is neither listed nor writable.
 */
class ModelCapacityScreenTest extends TestCase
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

    private function product(string $slug, bool $tracked = false, ?int $capacity = null): CatalogueProduct
    {
        return CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => $tracked, 'fleet_capacity' => $capacity]);
    }

    private function unit(CatalogueProduct $product, string $no): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => $no, 'size' => null, 'condition_note' => null,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function booking(CatalogueProduct $product, string $from, string $to, int $quantity): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => $product->id,
            'quantity' => $quantity, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    /** @return list<int> */
    private function listed(): array
    {
        return array_column((new ModelCapacityScreen)->rows(), 'id');
    }

    public function test_the_list_holds_exactly_the_counted_models_without_units_and_without_capacity_and_counts_them(): void
    {
        $a = $this->product('bag-a');
        $b = $this->product('bag-b');
        $this->product('has-capacity', false, 4);
        $this->product('has-zero', false, 0);
        $tracked = $this->product('tent', true);
        $this->unit($tracked, 'T-1');
        $this->product('tracked-no-units-yet', true);

        $this->assertSame([$a->id, $b->id], $this->listed());
        Livewire::test(ModelCapacityScreen::class)->assertSeeHtml('Моделей без місткості: <strong>2</strong>')
            ->assertSeeHtml('data-cap-row="'.$a->id.'"')->assertDontSeeHtml('data-cap-row="'.$tracked->id.'"');
    }

    public function test_a_number_is_saved_the_row_leaves_the_list_and_the_product_card_shows_it(): void
    {
        $a = $this->product('bag-a');
        $b = $this->product('bag-b');

        Livewire::test(ModelCapacityScreen::class)
            ->set('values.'.$a->id, '7')->set('values.'.$b->id, '12')
            ->call('save');

        $this->assertSame(7, $a->fresh()->fleet_capacity);
        $this->assertSame(12, $b->fresh()->fleet_capacity);
        $this->assertFalse($a->fresh()->tracks_units, 'the way of tracking is not touched');
        $this->assertSame([], $this->listed());
        Livewire::test(EditCatalogueProduct::class, ['record' => $a->getRouteKey()])->assertFormSet(['fleet_capacity' => 7]);
    }

    public function test_an_empty_row_writes_nothing_and_stays_unknown(): void
    {
        $a = $this->product('bag-a');
        $b = $this->product('bag-b');
        $writes = 0;
        DB::listen(function ($q) use (&$writes) {
            if (str_starts_with(strtolower($q->sql), 'update `catalogue_products`') || str_starts_with(strtolower($q->sql), 'update catalogue_products')) {
                $writes++;
            }
        });

        Livewire::test(ModelCapacityScreen::class)
            ->set('values.'.$a->id, '')->set('values.'.$b->id, '   ')
            ->call('save');

        $this->assertNull($a->fresh()->fleet_capacity);
        $this->assertNull($b->fresh()->fleet_capacity);
        $this->assertSame(0, $writes, 'no UPDATE at all for empty rows');
        $this->assertSame([$a->id, $b->id], $this->listed());
    }

    public function test_zero_is_saved_as_zero_and_is_not_the_same_as_empty(): void
    {
        $zero = $this->product('zero');
        $empty = $this->product('empty');

        Livewire::test(ModelCapacityScreen::class)
            ->set('values.'.$zero->id, '0')->set('values.'.$empty->id, '')
            ->call('save');

        $this->assertSame(0, $zero->fresh()->fleet_capacity, 'a statement: none');
        $this->assertNull($empty->fresh()->fleet_capacity, 'unknown');
        $this->assertSame(0, $zero->fresh()->capacity());
        $this->assertNull($empty->fresh()->capacity());
        $this->assertSame([$empty->id], $this->listed());
    }

    public function test_the_peak_is_shown_beside_the_row_and_is_never_put_in_the_field_or_saved(): void
    {
        $busy = $this->product('busy');
        $quiet = $this->product('quiet');
        $this->booking($busy, '2026-10-05', '2026-10-07', 5);
        $this->booking($busy, '2026-10-06', '2026-10-08', 3);

        $page = Livewire::test(ModelCapacityScreen::class);
        $page->assertSeeHtml('data-cap-peak="'.$busy->id.'">8<')
            ->assertSeeHtml('data-cap-peak="'.$quiet->id.'">немає<')
            ->assertSet('values', []);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*value=/', $page->html(), 'no input carries a value on open');

        $page->set('values.'.$quiet->id, '2')->call('save');

        $this->assertNull($busy->fresh()->fleet_capacity, 'the peak of 8 was not written');
        $this->assertSame(2, $quiet->fresh()->fleet_capacity);
    }

    public function test_a_model_tracked_unit_by_unit_is_not_listed_and_a_forged_value_for_it_is_not_written(): void
    {
        $tent = $this->product('tent', true);
        $this->unit($tent, 'T-1');
        $trackedBare = $this->product('tracked-bare', true);

        $this->assertNotContains($tent->id, $this->listed());
        $this->assertNotContains($trackedBare->id, $this->listed());

        Livewire::test(ModelCapacityScreen::class)
            ->set('values.'.$tent->id, '9')->set('values.'.$trackedBare->id, '9')
            ->call('save');

        $this->assertNull($tent->fresh()->fleet_capacity);
        $this->assertNull($trackedBare->fresh()->fleet_capacity);
        $this->assertTrue($tent->fresh()->tracks_units, 'tracking is not switched off from here');
        $this->assertTrue($trackedBare->fresh()->tracks_units);
    }

    public function test_a_counted_model_that_somehow_has_units_is_not_listed(): void
    {
        $odd = $this->product('odd', true);
        $this->unit($odd, 'O-1');
        DB::table('catalogue_products')->where('id', $odd->id)->update(['tracks_units' => false]);

        $this->assertNotContains($odd->id, $this->listed(), 'units mean the number comes from them, not from a typed field');
    }

    public function test_the_model_guard_still_refuses_a_capacity_on_a_tracked_model(): void
    {
        $tent = $this->product('tent', true);

        $this->expectException(RuntimeException::class);
        $tent->update(['fleet_capacity' => 3]);
    }

    public function test_a_model_that_got_a_capacity_meanwhile_is_not_overwritten(): void
    {
        $a = $this->product('bag-a');
        $page = Livewire::test(ModelCapacityScreen::class)->set('values.'.$a->id, '7');
        $a->update(['fleet_capacity' => 3]);

        $page->call('save');

        $this->assertSame(3, $a->fresh()->fleet_capacity);
    }

    public function test_a_bad_value_saves_nothing_at_all(): void
    {
        $a = $this->product('bag-a');
        $b = $this->product('bag-b');

        foreach (['-1', '2.5', 'abc'] as $bad) {
            Livewire::test(ModelCapacityScreen::class)
                ->set('values.'.$a->id, '5')->set('values.'.$b->id, $bad)
                ->call('save');
        }

        $this->assertNull($a->fresh()->fleet_capacity, 'the good row is not saved beside a bad one');
        $this->assertNull($b->fresh()->fleet_capacity);
    }

    public function test_after_entering_a_capacity_the_board_shows_the_number_instead_of_unknown(): void
    {
        $a = $this->product('bag-a');
        $this->booking($a, '2026-10-05', '2026-10-06', 2);
        $model = fn () => collect(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'))['groups'])
            ->flatMap(fn ($g) => $g['models'])->firstWhere('product_id', $a->id);

        $this->assertNull($model()['units']);

        Livewire::test(ModelCapacityScreen::class)->set('values.'.$a->id, '6')->call('save');

        $this->assertSame(6, $model()['units']);
        $this->assertSame('counted', $model()['mode']);
    }

    public function test_the_number_of_queries_does_not_depend_on_the_number_of_rows(): void
    {
        $count = function (): int {
            app()->forgetInstance(\App\Modules\Rental\Fleet\HistoricalPeak::class);
            DB::flushQueryLog();
            DB::enableQueryLog();
            (new ModelCapacityScreen)->rows();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        foreach (range(1, 3) as $i) {
            $this->booking($this->product("few-{$i}"), '2026-10-05', '2026-10-06', 1);
        }
        $few = $count();
        foreach (range(1, 30) as $i) {
            $this->booking($this->product("many-{$i}"), '2026-10-05', '2026-10-06', 1);
        }

        $this->assertSame(3, $few, 'models, their names, the peak');
        $this->assertSame(3, $count(), 'the same with 33 rows as with 3');
    }

    public function test_over_real_http_full_access_opens_it_staff_and_guests_do_not(): void
    {
        $a = $this->product('bag-a');

        $this->get(ModelCapacityScreen::getUrl())->assertOk()->assertSee('Моделей без місткості')->assertSee('wire:model="values.'.$a->id.'"', false);

        $this->actingAs(User::factory()->staff()->create());
        $this->get(ModelCapacityScreen::getUrl())->assertForbidden();
        Livewire::test(ModelCapacityScreen::class)->assertForbidden();

        auth()->logout();
        $this->get(ModelCapacityScreen::getUrl())->assertRedirect();
    }
}
