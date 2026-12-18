<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Actions\TransitionUnit;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\RelationManagers\EventsRelationManager;
use App\Modules\Rental\Journal\FleetUnitEventsSource;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-551: a save of the unit's card leaves ONE event naming every field it changed, with was -> became in the note;
 * a save that changes nothing leaves none; a change of state keeps writing exactly its own event.
 */
class FleetUnitEditJournalTest extends TestCase
{
    use RefreshDatabase;

    private Location $depot;

    private Location $shop;

    private CatalogueProduct $product;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        $this->depot = Location::create(['code' => 'p551a', 'name' => 'Склад', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->shop = Location::create(['code' => 'p551b', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->product = CatalogueProduct::create(['slug' => 'p551', 'servicing_days' => 1, 'tracks_units' => true]);
        $this->owner = User::factory()->fullAccess()->create(['name' => 'Власник Тест']);
        $this->actingAs($this->owner);
    }

    private function variant(string $name, string $condition = 'used'): CatalogueProductVariant
    {
        $v = CatalogueProductVariant::create(['catalogue_product_id' => $this->product->id, 'condition' => $condition, 'is_available' => true, 'sort' => 1, 'article' => 'a-'.$name]);
        $v->translations()->create(['locale' => 'uk', 'name' => $name]);

        return $v;
    }

    private function unit(?CatalogueProductVariant $v = null): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->product->id, 'inventory_no' => 'SOL-1', 'catalogue_product_variant_id' => $v?->id,
            'current_location_id' => $this->depot->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01', 'condition_note' => 'цілий',
        ]);
    }

    private function save(FleetUnit $unit, array $form): void
    {
        $page = Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()]);
        if ($form !== []) {
            $page->fillForm($form);
        }
        $page->call('save')->assertHasNoFormErrors();
    }

    /** @return Collection<int, FleetUnitEvent> */
    private function edits(FleetUnit $unit)
    {
        return FleetUnitEvent::query()->where('fleet_unit_id', $unit->id)->where('type', FleetUnitEventType::Edited->value)->get();
    }

    public function test_changing_the_variant_leaves_a_record_with_was_and_became(): void
    {
        $red = $this->variant('Червоний');
        $green = $this->variant('Зелений');
        $unit = $this->unit($red);

        $this->save($unit, ['catalogue_product_variant_id' => $green->id]);

        $event = $this->edits($unit)->sole();
        $this->assertSame('Змінено — варіант: «Червоний» → «Зелений»', $event->note);
        $this->assertSame($this->owner->id, $event->actor_id);
    }

    public function test_naming_a_variant_for_the_first_time_says_it_was_not_named(): void
    {
        $red = $this->variant('Червоний');
        $this->variant('Зелений');
        $unit = $this->unit();

        $this->save($unit, ['catalogue_product_variant_id' => $red->id]);

        $this->assertSame('Змінено — варіант: не названо → «Червоний»', $this->edits($unit)->sole()->note);
    }

    public function test_each_other_field_leaves_a_record_of_its_own(): void
    {
        $unit = $this->unit();
        $this->variant('Один');
        $this->variant('Два');

        $this->save($unit, ['inventory_no' => 'SOL-2']);
        $this->assertSame('Змінено — інвентарний номер: «SOL-1» → «SOL-2»', $this->edits($unit)->last()->note);

        $this->save($unit->fresh(), ['current_location_id' => $this->shop->id]);
        $this->assertSame('Змінено — розташування: «Склад» → «Магазин»', $this->edits($unit)->last()->note);
        $this->assertSame($this->shop->id, $this->edits($unit)->last()->location_id, 'the event carries the place the unit is at now');

        $this->save($unit->fresh(), ['acquired_at' => '2025-01-02']);
        $this->assertSame('Змінено — дата придбання: 01.05.2024 → 02.01.2025', $this->edits($unit)->last()->note);

        $this->save($unit->fresh(), ['condition_note' => 'подряпина']);
        $this->assertSame('Змінено — примітка про стан: «цілий» → «подряпина»', $this->edits($unit)->last()->note);

        $this->assertCount(4, $this->edits($unit), 'four saves, four records');
    }

    public function test_one_save_is_one_record_naming_every_changed_field(): void
    {
        $unit = $this->unit();
        $this->variant('Один');
        $this->variant('Два');

        $this->save($unit, ['inventory_no' => 'SOL-9', 'condition_note' => null, 'current_location_id' => $this->shop->id]);

        $event = $this->edits($unit)->sole();
        $this->assertSame('Змінено — інвентарний номер: «SOL-1» → «SOL-9»; розташування: «Склад» → «Магазин»; примітка про стан: «цілий» → порожньо', $event->note);
    }

    public function test_a_save_that_changes_nothing_leaves_nothing(): void
    {
        $unit = $this->unit();
        $this->variant('Один');
        $this->variant('Два');

        $this->save($unit, []);
        $this->save($unit->fresh(), ['inventory_no' => 'SOL-1', 'condition_note' => 'цілий', 'current_location_id' => $this->depot->id]);

        $this->assertSame(0, FleetUnitEvent::query()->count());
    }

    public function test_a_change_of_state_still_leaves_exactly_its_own_event(): void
    {
        $unit = $this->unit();

        app(TransitionUnit::class)($unit, FleetUnitStatus::Repair, $this->owner, 'зламано');

        $this->assertSame(['status_changed'], FleetUnitEvent::query()->pluck('type')->map->value->all());
        $this->assertCount(0, $this->edits($unit));
    }

    public function test_saving_the_form_of_a_unit_in_another_state_does_not_write_a_state_event(): void
    {
        $unit = $this->unit();
        app(TransitionUnit::class)($unit, FleetUnitStatus::Repair, $this->owner, 'зламано');
        $this->variant('Один');
        $this->variant('Два');

        $this->save($unit->fresh(), ['inventory_no' => 'SOL-3']);

        $this->assertSame(['edited', 'status_changed'], FleetUnitEvent::query()->orderBy('type')->pluck('type')->map->value->all());
        $this->assertSame(FleetUnitStatus::Repair, $this->edits($unit)->sole()->to_status, 'the event holds the state the unit had');
    }

    public function test_a_long_condition_note_does_not_break_the_save_and_names_the_field(): void
    {
        $unit = $this->unit();
        $this->variant('Один');
        $this->variant('Два');
        $long = str_repeat('Дуже довга примітка. ', 12); // 252 chars, the column allows 255
        $long2 = str_repeat('Інша довга примітка. ', 12);
        $unit->update(['condition_note' => $long]);

        $this->save($unit->fresh(), ['condition_note' => $long2, 'inventory_no' => 'SOL-7']);

        $this->assertSame($long2, $unit->fresh()->condition_note, 'the unit itself keeps the whole text');
        $note = $this->edits($unit)->sole()->note;
        $this->assertLessThanOrEqual(255, mb_strlen($note));
        $this->assertStringContainsString('інвентарний номер: «SOL-1» → «SOL-7»', $note);
        $this->assertStringContainsString('примітка про стан', $note);
        $this->assertStringContainsString('…', $note, 'the long values are cut, and the cut is visible');
    }

    public function test_the_journal_of_the_unit_shows_the_record_and_who_made_it(): void
    {
        $unit = $this->unit();
        $this->variant('Один');
        $this->variant('Два');
        $this->save($unit, ['inventory_no' => 'SOL-2']);

        $html = Livewire::test(EventsRelationManager::class, ['ownerRecord' => $unit->fresh(), 'pageClass' => EditFleetUnit::class])->html();

        $this->assertStringContainsString('Правка картки', $html);
        $this->assertStringContainsString('Власник Тест', $html);
        $this->assertStringContainsString('SOL-2', $html);
        $this->assertStringNotContainsString('>edited<', preg_replace('/\s+/', '', $html) ?? '');
    }

    public function test_the_empty_journal_speaks_ukrainian(): void
    {
        $unit = $this->unit();

        $html = Livewire::test(EventsRelationManager::class, ['ownerRecord' => $unit, 'pageClass' => EditFleetUnit::class])->html();

        $this->assertStringContainsString('У журналі ще немає записів', $html);
        $this->assertStringNotContainsString('fleet unit events', $html);
        $this->assertStringNotContainsString('fleet unit event', $html);
    }

    public function test_the_screen_of_journals_reads_the_record_without_a_lying_arrow(): void
    {
        $unit = $this->unit();
        $this->variant('Один');
        $this->variant('Два');
        $this->save($unit, ['inventory_no' => 'SOL-2']);
        $id = $this->edits($unit)->sole()->id;

        $entry = app(FleetUnitEventsSource::class)->entries([$id])[$id];

        $this->assertStringContainsString('Правка картки', $entry->text);
        $this->assertStringContainsString('інвентарний номер: «SOL-1» → «SOL-2»', $entry->text);
        $this->assertStringNotContainsString('→ Готов', $entry->text);
    }

    public function test_a_real_request_opens_the_unit_with_an_edit_in_its_journal(): void
    {
        $unit = $this->unit();
        $this->variant('Один');
        $this->variant('Два');
        $this->save($unit, ['inventory_no' => 'SOL-2']);

        $this->get(FleetUnitResource::getUrl('edit', ['record' => $unit]))->assertOk();
    }
}
