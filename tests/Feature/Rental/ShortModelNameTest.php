<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * P-110 (docs/tasks/P-110-short-model-name.md): the working name of a model is a field a person
 * types. The board shows it in the column header, else the full catalogue name; nothing fills it.
 */
class ShortModelNameTest extends TestCase
{
    use RefreshDatabase;

    private const FULL = 'Прокат двухместной палатки Terra Incognita Alfa 2+1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->fullAccess()->create());
    }

    /** A tracked model with one unit, so it has a column on the board. */
    private function onBoard(string $slug, array $extra = []): CatalogueProduct
    {
        $location = Location::firstOrCreate(['code' => 'main'], ['name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => true] + $extra);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'ru', 'name' => self::FULL]);
        FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => strtoupper($slug).'-1',
            'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);

        return $product;
    }

    private function header(CatalogueProduct $product): array
    {
        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'));

        return collect($grid['groups'])->flatMap(fn ($g) => $g['models'])->firstWhere('product_id', $product->id);
    }

    public function test_a_product_has_a_short_name_that_can_be_entered_and_changed_in_the_admin(): void
    {
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'short_name'));

        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm([
                'slug' => 'alfa', 'servicing_days' => 1, 'short_name' => 'Alfa 2+1',
                'translations' => ['ru' => ['name' => self::FULL]],
                'tariff' => ['currency' => 'UAH', 'price_next' => 60, 'tier_count' => 14],
            ])
            ->call('create')
            ->assertHasNoFormErrors();
        $product = CatalogueProduct::where('slug', 'alfa')->firstOrFail();
        $this->assertSame('Alfa 2+1', $product->short_name);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->assertFormSet(['short_name' => 'Alfa 2+1'])
            ->fillForm(['short_name' => 'Alfa 2'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Alfa 2', $product->fresh()->short_name);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['short_name' => '   '])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($product->fresh()->short_name, 'blank is "not entered", never an empty string');

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['short_name' => str_repeat('x', 65)])
            ->call('save')
            ->assertHasFormErrors(['short_name']);
    }

    public function test_the_board_header_shows_the_short_name_and_without_one_the_full_name(): void
    {
        $with = $this->onBoard('with', ['short_name' => 'Alfa 2+1']);
        $without = $this->onBoard('without');

        $this->assertSame('Alfa 2+1', $this->header($with)['short_name']);
        $this->assertNull($this->header($without)['short_name']);
        $this->assertSame(self::FULL, $this->header($with)['name'], 'the full name stays in the data, for the tooltip');

        $html = Livewire::test(OccupancyBoard::class)->set('month', '2026-10')
            ->assertSeeHtml('class="occ-model" colspan="2" title="'.self::FULL.'" data-short="1">Alfa 2+1</th>')
            ->assertSeeHtml('class="occ-model" colspan="2" title="'.self::FULL.'" data-short="0">'.self::FULL.'</th>')
            ->html();
        $this->assertSame(1, substr_count($html, 'data-short="1"'));
        $this->assertSame(1, substr_count($html, 'data-short="0"'));
    }

    public function test_an_empty_short_name_is_filled_by_nothing(): void
    {
        $product = $this->onBoard('plain', ['min_rental_days' => 2]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => 'Намет Alfa 2+1']);
        $product->variants()->create(['article' => 'Alfa 2', 'condition' => 'new', 'is_available' => true, 'sort' => 1]);

        $this->assertNull($product->fresh()->short_name, 'not set from the name or the article');

        $product->update(['servicing_days' => 3, 'is_published' => true]);
        $product->translations()->where('locale', 'ru')->update(['name' => 'Інша назва']);
        $this->assertNull($product->fresh()->short_name, 'saving anything else does not fill it');

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->assertFormSet(['short_name' => null])
            ->fillForm(['servicing_days' => 4])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($product->fresh()->short_name, 'opening and saving the form does not fill it');
        $this->assertNull(DB::table('catalogue_products')->where('id', $product->id)->value('short_name'));
    }

    public function test_the_short_name_is_read_only_by_the_board_and_the_admin_form(): void
    {
        // P-620 (04.11): there is now a SECOND column with this name, and it is a different thing - the short
        // name of a CATEGORY, on `catalogue_category_translations`, which the side catalogue of the storefront
        // says out loud («Намети» for «Прокат наметів»). It is the owner's word, typed per language in the
        // admin, and it has nothing to do with the model name of the board. The six files that carry it are
        // named below, each one marked, so this list keeps doing its one job: no NEW file reads either column
        // without somebody deciding that it should.
        $allowed = [
            'app/Modules/Rental/Availability/OccupancyGrid.php',
            // P-123: the sheet import writes the name, and only from the owner-confirmed list.
            'app/Modules/Rental/Console/Commands/RentalFleetApplySheetCommand.php',
            'app/Modules/Rental/Filament/Resources/BoardGroups/Pages/BoardModelOrder.php',
            // P-620: the CATEGORY's short name - the field, and the two pages that load and save it.
            'app/Modules/Rental/Filament/Resources/CatalogueCategories/CatalogueCategoryResource.php',
            'app/Modules/Rental/Filament/Resources/CatalogueCategories/Pages/CreateCatalogueCategory.php',
            'app/Modules/Rental/Filament/Resources/CatalogueCategories/Pages/EditCatalogueCategory.php',
            'app/Modules/Rental/Filament/Resources/CatalogueProducts/CatalogueProductResource.php',
            'app/Modules/Rental/Fleet/Sheet/FleetSheetApplier.php',
            // P-620: the CATEGORY's short name lives on the translation, so the model has it among its fields.
            'app/Modules/Rental/Models/CatalogueCategoryTranslation.php',
            'app/Modules/Rental/Models/CatalogueProduct.php',
            // P-620: the menu of the storefront hands the CATEGORY's short name to the side catalogue. This is
            // the one storefront reader, and it is of the other column: the model name of the board still
            // reaches no page of the shop.
            'app/Modules/Sites/Support/StorefrontMenu.php',
            // P-260: database/ is scanned too. The P-257 work moved here from the command, out of the guard's sight.
            // The migration that created the column and can drop it.
            'database/migrations/2026_10_04_000017_add_short_name_to_catalogue_products.php',
            // Only places its own column: `->after('short_name')` names the column it sits behind, it does not read it.
            'database/migrations/2026_10_04_000019_add_board_sort_to_catalogue_products.php',
            // P-620: the migration that creates the CATEGORY's column and can drop it.
            'database/migrations/2026_11_04_000001_add_short_name_to_catalogue_category_translations.php',
            // P-632: NAMES it in a sentence and does not read it - the icon of a section sits on the category
            // and the short name on its translation, and the migration says which and why. The same standing
            // as the `->after('short_name')` line above: a mention is not a reader.
            'database/migrations/2026_11_07_000001_add_icon_to_catalogue_categories.php',
            // P-620: the seven short names of the SECTIONS, as the owner wrote them on 04.11.
            'database/seeders/CategoryShortNamesSeeder.php',
            // The seven names dictated by the owner and the only path that writes them (P-257).
            'database/seeders/ProductShortNamesSeeder.php',
            'resources/views/filament/rental/fleet/occupancy-board.blade.php',
        ];
        $found = [];
        // `tests` is deliberately not scanned (P-260): tests must name the column to test it, so scanning them
        // would turn the guard into a list of tests. Not an oversight: do not add it.
        foreach ((new Finder)->files()->in([base_path('app'), base_path('database'), base_path('resources'), base_path('routes')])->name(['*.php', '*.js']) as $file) {
            // P-143: `short_name_only` is an array flag of the map screen, not the column.
            // Matching the bare substring reported three files that never read `short_name`,
            // and widening the allow-list would have blinded the guard for them for good.
            if (preg_match('/short_name(?![_a-zA-Z0-9])/', $file->getContents()) === 1) {
                $found[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }
        sort($found);
        $this->assertSame($allowed, $found, 'the short name is for the board: no storefront, mail or order document may read it');
    }

    public function test_the_catalogue_names_are_untouched_by_the_short_name(): void
    {
        $product = $this->onBoard('keeps', ['short_name' => 'Alfa 2+1']);
        $product->update(['short_name' => 'Alfa 2']);

        $this->assertSame(self::FULL, $product->translations()->where('locale', 'ru')->value('name'));
        $this->assertSame(1, DB::table('catalogue_product_translations')->count());
    }
}
