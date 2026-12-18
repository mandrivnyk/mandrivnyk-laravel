<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Catalogue\RentalChoiceSource;
use App\Modules\Rental\Catalogue\VariantLanguageGap;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\CreateFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Sites\Catalogue\RentalVariants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));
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

    /**
     * P-579: until this card a variant with no name in ANY language was visible NOWHERE in the catalogue - only on the
     * card of a unit that happened to point at it. On dev there is not one such unit (0 of 157 nameless variants,
     * measured 01.11), so the whole hole was invisible: nobody names what nobody can see.
     */
    public function test_the_catalogue_list_counts_the_unreadable_variants_and_says_which_they_are(): void
    {
        $p = $this->product('p579-holes');
        $named = $this->variant($p, 'used', 'Колір: хакі', 1);
        $bare = $this->variant($p, 'new', null, 2);                       // no name text at all
        $stateOnly = $this->variant($p, 'used', 'б/у', 3, 'б/у');          // a name that is only the state
        $clean = $this->product('p579-clean');
        $this->variant($clean, 'used', 'Колір: синій', 1);

        $page = Livewire::test(ListCatalogueProducts::class);
        $table = $page->instance()->getTable();
        $cell = fn (CatalogueProduct $product) => $table->getColumn('nameless_variants')
            ->record($page->instance()->getTableRecords()->firstWhere('id', $product->id));

        // The owner's narrowing of 01.11: ONLY the one with nothing typed. The «б/у» row is the lighter illness -
        // something was typed, it is visible and it is fixed by ordinary translating - and 153 of those on dev
        // would drown the four this column exists for.
        $this->assertSame(1, $cell($p)->getState(), 'only the one with no text at all');
        $this->assertSame(0, $cell($clean)->getState());

        $note = (string) $cell($p)->getDescriptionBelow();
        $this->assertStringContainsString('#'.$bare->id.' новий — назви немає зовсім', $note);
        $this->assertStringNotContainsString('#'.$stateOnly->id, $note, 'a name that is only the state is not this column\'s hole');
        $this->assertStringNotContainsString('#'.$named->id, $note, 'a variant a customer CAN read is no hole');
        $this->assertSame('', (string) $cell($clean)->getDescriptionBelow());
    }

    public function test_the_filter_leaves_exactly_the_products_with_a_variant_nobody_has_named(): void
    {
        $holes = $this->product('p579-holes');
        $this->variant($holes, 'used', null, 1);
        $clean = $this->product('p579-clean');
        $this->variant($clean, 'used', 'Колір: синій', 1);
        // Typed, and still unreadable after the composer strips the state - the neighbouring illness, which this
        // filter deliberately leaves alone (the owner's narrowing of 01.11).
        $stateOnly = $this->product('p579-state');
        $this->variant($stateOnly, 'used', 'б/у', 1, 'б/у');

        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('nameless_variants', true)
            ->assertCanSeeTableRecords([$holes])
            ->assertCanNotSeeTableRecords([$clean, $stateOnly])
            ->removeTableFilter('nameless_variants')
            ->assertCanSeeTableRecords([$holes, $clean, $stateOnly]);
    }

    /**
     * The three predicates are three different questions, and the column answers the NARROWEST of them. Held
     * together here so that none of them can quietly become another.
     */
    public function test_blank_is_narrower_than_nameless_which_is_narrower_than_lacking_ukrainian(): void
    {
        $p = $this->product('p579-three');
        $bare = $this->variant($p, 'used', null, 1);                   // nothing typed anywhere
        $empty = $this->variant($p, 'used', '  ', 2, '');              // typed, but empty in both languages
        $stateOnly = $this->variant($p, 'used', 'б/у', 3, 'б/у');      // typed, readable, and only the state
        $ruOnly = $this->variant($p, 'used', null, 4, 'Цвет: хаки');   // typed in Russian alone

        foreach ([$bare, $empty] as $blank) {
            $this->assertTrue(VariantLanguageGap::isBlank($blank), 'nobody typed anything');
            $this->assertTrue(VariantLanguageGap::isNameless($blank), 'so there is nothing to read either');
        }

        $this->assertFalse(VariantLanguageGap::isBlank($stateOnly), 'something WAS typed - it is just not a name');
        $this->assertTrue(VariantLanguageGap::isNameless($stateOnly), 'and the composer leaves nothing of it');

        $this->assertFalse(VariantLanguageGap::isBlank($ruOnly));
        $this->assertFalse(VariantLanguageGap::isNameless($ruOnly), 'a customer reads it in Russian');
        $this->assertTrue(VariantLanguageGap::lacks($ruOnly), 'and P-547 still says what it always said');
    }

    /** The two illnesses are not the same one, and P-579 must not be read as P-547 (P-547 stays as it was). */
    public function test_nameless_in_any_language_is_not_the_same_as_lacking_ukrainian(): void
    {
        $p = $this->product('p579-two-illnesses');
        $ruOnly = $this->variant($p, 'used', null, 1, 'Цвет: хаки');
        $stateOnly = $this->variant($p, 'used', 'б/у', 2, 'б/у');

        $this->assertTrue(VariantLanguageGap::lacks($ruOnly), 'no Ukrainian row');
        $this->assertFalse(VariantLanguageGap::isNameless($ruOnly), 'but a customer can read it - in Russian');

        $this->assertFalse(VariantLanguageGap::lacks($stateOnly), 'the Ukrainian row is there and is not empty');
        $this->assertTrue(VariantLanguageGap::isNameless($stateOnly), 'and still nothing to read: the state is not a name');
    }

    /** Nothing is translated and nothing is written: the screen only reads (E-06 stays whole). */
    public function test_showing_the_holes_writes_nothing(): void
    {
        $p = $this->product('p579-readonly');
        $this->variant($p, 'used', null, 1);
        $this->variant($p, 'used', 'б/у', 2, 'б/у');
        $before = DB::table('catalogue_variant_translations')->count();

        Livewire::test(ListCatalogueProducts::class)->filterTable('nameless_variants', true);

        $this->assertSame($before, DB::table('catalogue_variant_translations')->count());
        $this->assertDatabaseMissing('catalogue_variant_translations', ['locale' => 'uk', 'name' => 'назви немає зовсім']);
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
