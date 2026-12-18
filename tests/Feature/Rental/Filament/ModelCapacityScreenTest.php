<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\ModelCapacityScreen;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Fleet\HistoricalPeak;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use RuntimeException;
use Tests\Concerns\AssertsNotificationBody;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-145: the capacity of counted models entered as a list. The rules that carry it: the peak is a
 * hint and never a value, empty writes nothing, 0 is its own statement, and a model tracked unit
 * by unit is neither listed nor writable.
 */
class ModelCapacityScreenTest extends TestCase
{
    use AssertsNotificationBody;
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

    private function product(string $slug, bool $tracked = false, ?int $capacity = null): CatalogueProduct
    {
        return CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => $tracked, 'fleet_capacity' => $capacity]);
    }

    private function unit(CatalogueProduct $product, string $no): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => $no, 'condition_note' => null,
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

    /** @return array{title:string,body:string} */
    private function lastNotification($page): array
    {
        $n = $this->sentNotifications()->last();

        return ['title' => (string) $n?->getTitle(), 'body' => (string) $n?->getBody()];
    }

    /** @return list<int> */
    private function listed(): array
    {
        return array_column((new ModelCapacityScreen)->rows(), 'id');
    }

    public function test_the_list_holds_every_counted_model_without_units_empty_ones_first_and_counts_only_the_empty(): void
    {
        $filled = $this->product('has-capacity', false, 4);
        $a = $this->product('bag-a');
        $zero = $this->product('has-zero', false, 0);
        $b = $this->product('bag-b');
        $tracked = $this->product('tent', true);
        $this->unit($tracked, 'T-1');
        $this->product('tracked-no-units-yet', true);

        $this->assertSame([$a->id, $b->id, $filled->id, $zero->id], $this->listed(), 'empty first, no filter hides the rest');
        Livewire::test(ModelCapacityScreen::class)->assertSeeHtml('Моделей без місткості: <strong>2</strong> з 4')
            ->assertSeeHtml('data-cap-row="'.$a->id.'"')->assertDontSeeHtml('data-cap-row="'.$tracked->id.'"');
    }

    public function test_a_number_is_saved_the_row_stays_with_its_number_and_the_product_card_shows_it(): void
    {
        $a = $this->product('bag-a');
        $b = $this->product('bag-b');

        Livewire::test(ModelCapacityScreen::class)
            ->set('values.'.$a->id, '7')->set('values.'.$b->id, '12')
            ->call('save');

        $this->assertSame(7, $a->fresh()->fleet_capacity);
        $this->assertSame(12, $b->fresh()->fleet_capacity);
        $this->assertFalse($a->fresh()->tracks_units, 'the way of tracking is not touched');
        $this->assertSame([$a->id, $b->id], $this->listed(), 'P-171: a saved row does not vanish');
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
        $this->assertSame([$empty->id, $zero->id], $this->listed());
        Livewire::test(ModelCapacityScreen::class)->assertSet('values.'.$zero->id, '0')->assertSeeHtml('Моделей без місткості: <strong>1</strong> з 2');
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

    public function test_a_saved_capacity_is_in_the_field_after_reload_over_real_http(): void
    {
        $a = $this->product('bag-a', false, 7);
        $zero = $this->product('zero', false, 0);
        $empty = $this->product('empty');

        $html = $this->get(ModelCapacityScreen::getUrl())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input[^>]*id="cap-input-'.$a->id.'"[^>]*value="7"|<input[^>]*value="7"[^>]*id="cap-input-'.$a->id.'"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*value="0"[^>]*>/', $html, 'zero is shown as zero');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="cap-input-'.$empty->id.'"[^>]*value=|<input[^>]*value=[^>]*id="cap-input-'.$empty->id.'"/', $html);
        Livewire::test(ModelCapacityScreen::class)->assertSet('values.'.$a->id, '7')->assertSet('values.'.$zero->id, '0')->assertSet('values', [$a->id => '7', $zero->id => '0']);
    }

    public function test_a_saved_capacity_can_be_corrected_and_the_correction_is_stored(): void
    {
        $a = $this->product('bag-a', false, 5);
        $other = $this->product('bag-b', false, 9);

        Livewire::test(ModelCapacityScreen::class)->set('values.'.$a->id, '8')->call('save');

        $this->assertSame(8, $a->fresh()->fleet_capacity);
        $this->assertSame(9, $other->fresh()->fleet_capacity, 'the untouched filled row is not rewritten');
        $this->assertContains($a->id, $this->listed());
        Livewire::test(ModelCapacityScreen::class)->assertSet('values.'.$a->id, '8');
    }

    public function test_a_correction_to_zero_is_stored_as_zero(): void
    {
        $a = $this->product('bag-a', false, 5);

        Livewire::test(ModelCapacityScreen::class)->set('values.'.$a->id, '0')->call('save');

        $this->assertSame(0, $a->fresh()->fleet_capacity);
    }

    public function test_clearing_a_filled_field_does_not_erase_the_saved_number_and_says_so(): void
    {
        $a = $this->product('bag-a', false, 5);
        $b = $this->product('bag-b');
        $writes = 0;
        DB::listen(function ($q) use (&$writes) {
            if (str_starts_with(strtolower($q->sql), 'update `catalogue_products`')) {
                $writes++;
            }
        });

        $page = Livewire::test(ModelCapacityScreen::class)
            ->set('values.'.$a->id, '')->set('values.'.$b->id, '3')
            ->call('save');
        $note = $this->lastNotification($page);
        $this->assertSame('Збережено моделей: 1', $note['title']);
        $this->assertStringContainsString('збережене число лишилося без змін: '.$a->id, $note['body']);

        $this->assertSame(5, $a->fresh()->fleet_capacity, 'empty never erases');
        $this->assertSame(3, $b->fresh()->fleet_capacity);
        $this->assertSame(1, $writes);
    }

    public function test_a_change_made_by_another_session_while_typing_is_refused_and_named(): void
    {
        $filled = $this->product('bag-a', false, 5);
        $empty = $this->product('bag-b');
        $page = Livewire::test(ModelCapacityScreen::class)
            ->set('values.'.$filled->id, '8')->set('values.'.$empty->id, '7');
        $filled->update(['fleet_capacity' => 6]);
        $empty->update(['fleet_capacity' => 3]);

        $page->call('save');

        $note = $this->lastNotification($page);
        $this->assertSame('Збережено моделей: 0', $note['title']);
        $this->assertStringContainsString("товар {$filled->id}: число змінив хтось інший, поки ви набирали (було 5, стало 6, ваше 8 не записано)", $note['body']);
        $this->assertStringContainsString("товар {$empty->id}: число змінив хтось інший, поки ви набирали (було порожньо, стало 3, ваше 7 не записано)", $note['body']);

        $this->assertSame(6, $filled->fresh()->fleet_capacity, 'their number, not ours');
        $this->assertSame(3, $empty->fresh()->fleet_capacity);
    }

    public function test_the_baseline_of_the_conflict_check_cannot_be_forged_from_the_browser(): void
    {
        $a = $this->product('bag-a', false, 5);
        $page = Livewire::test(ModelCapacityScreen::class);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('loaded.'.$a->id, 99);
    }

    public function test_a_model_that_became_tracked_while_typing_is_not_written(): void
    {
        $a = $this->product('bag-a');
        $page = Livewire::test(ModelCapacityScreen::class)->set('values.'.$a->id, '7');
        $a->update(['tracks_units' => true]);

        $page->call('save');

        $this->assertNull($a->fresh()->fleet_capacity);
    }

    public function test_each_row_is_read_across_name_and_field_are_tied_in_the_markup(): void
    {
        $a = $this->product('bag-a');

        $html = Livewire::test(ModelCapacityScreen::class)->html();

        $this->assertStringContainsString('class="adm-cap-table"', $html);
        $this->assertStringContainsString('id="cap-name-'.$a->id.'"', $html);
        $this->assertMatchesRegularExpression('/<label for="cap-input-'.$a->id.'">/', $html, 'the name is the label of its own input');
        $this->assertStringContainsString('id="cap-input-'.$a->id.'"', $html);
        $this->assertStringContainsString('aria-labelledby="cap-name-'.$a->id.'"', $html);
        $this->assertMatchesRegularExpression('/<tr[^>]*data-cap-row="'.$a->id.'"[^>]*>\s*<td>[^<]*<\/td>\s*<th scope="row"[^>]*id="cap-name-'.$a->id.'">.*cap-input-'.$a->id.'.*data-cap-peak/s', $html, 'name, field and peak sit in one row, the field right after the name');
        $this->assertStringContainsString('rental-model-capacity', file_get_contents(app_path('Providers/AppServiceProvider.php')));
        $css = file_get_contents(resource_path('css/filament/rental/model-capacity.css'));
        $this->assertStringContainsString('nth-child(even)', $css);
        $this->assertStringContainsString('border-bottom', $css);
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
            app()->forgetInstance(HistoricalPeak::class);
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

    /** P-211: a bad value — the person reads what is accepted and which row was not, and that nothing was saved. */
    public function test_a_bad_value_names_the_rule_and_the_row_that_was_not_accepted(): void
    {
        $a = $this->product('bag-a');
        $b = $this->product('bag-b');

        Livewire::test(ModelCapacityScreen::class)
            ->set('values.'.$a->id, '5')->set('values.'.$b->id, 'abc')
            ->call('save');

        $this->assertNotificationBody('Нічого не збережено', 'Місткість — ціле число від 0', "товар {$b->id}: «abc»");
    }

    public function test_nothing_new_to_save_says_that_an_empty_field_means_unknown_and_erases_nothing(): void
    {
        $a = $this->product('bag-a');

        Livewire::test(ModelCapacityScreen::class)
            ->set('values.'.$a->id, '')
            ->call('save');

        $this->assertNotificationBody('Нічого не введено', 'Порожнє поле нічого не пише й не стирає збереженого', 'порожнє означає «невідомо»');
    }
}
