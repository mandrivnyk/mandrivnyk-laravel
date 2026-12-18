<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\BoardModelOrder;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\CreateBoardGroup;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\EditBoardGroup;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\ListBoardGroups;
use App\Modules\Rental\Models\BoardGroup;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * P-111: the order of the tabs and of the models inside a tab is set by dragging, never typed. "Все інше"
 * is derived and last, so it cannot be dragged; a model nobody placed goes after the placed ones, by name.
 */
class BoardOrderTest extends TestCase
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

    private function category(string $name): CatalogueCategory
    {
        $c = CatalogueCategory::create(['parent_id' => null, 'sort' => 1, 'is_active' => true, 'slug' => str($name)->slug()->toString() ?: 'c'.random_int(1, 99999)]);
        CatalogueCategoryTranslation::create(['catalogue_category_id' => $c->id, 'locale' => 'ru', 'name' => $name]);

        return $c;
    }

    private function model(string $name, ?CatalogueCategory $category, ?int $boardSort = null): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => str($name)->slug()->toString().random_int(1, 99999), 'servicing_days' => 1, 'tracks_units' => true]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => 'ru', 'name' => $name]);
        if ($category !== null) {
            $p->categories()->attach($category->id);
            $p->update(['catalogue_category_id' => $category->id]);
        }
        if ($boardSort !== null) {
            DB::table('catalogue_products')->where('id', $p->id)->update(['board_sort' => $boardSort]);
        }
        FleetUnit::create([
            'catalogue_product_id' => $p->id, 'inventory_no' => 'U'.$p->id, 'condition_note' => null,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);

        return $p;
    }

    private function group(string $name, int $sort, CatalogueCategory ...$categories): BoardGroup
    {
        $g = BoardGroup::create(['name' => $name, 'sort' => $sort]);
        $g->categories()->attach(array_map(fn ($c) => $c->id, $categories));

        return $g;
    }

    /** @return list<string> */
    private function tabNames(): array
    {
        return array_column(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'))['tabs'], 'name');
    }

    /** @return list<int> product ids in the order the board draws them in a tab */
    private function boardOrder(string $tab): array
    {
        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'), [], false, $tab);

        return collect($grid['groups'])->flatMap(fn ($g) => $g['models'])->pluck('product_id')->all();
    }

    public function test_tabs_are_dragged_and_the_new_order_is_on_the_board_after_a_reload(): void
    {
        $a = $this->category('A');
        $b = $this->category('B');
        $c = $this->category('C');
        $ga = $this->group('Аа', 1, $a);
        $gb = $this->group('Бб', 2, $b);
        $gc = $this->group('Вв', 3, $c);
        $this->assertSame(['Аа', 'Бб', 'Вв', 'Все інше'], $this->tabNames());

        Livewire::test(ListBoardGroups::class)->call('reorderTable', [$gc->id, $ga->id, $gb->id]);

        $this->assertSame(['Вв', 'Аа', 'Бб', 'Все інше'], $this->tabNames());
        $html = Livewire::test(OccupancyBoard::class)->set('month', '2026-10')->html();
        $this->assertLessThan(strpos($html, 'Аа'), strpos($html, 'Вв'));
        $this->assertLessThan(strpos($html, 'Бб'), strpos($html, 'Аа'));
    }

    public function test_the_rest_stays_last_and_cannot_be_dragged(): void
    {
        $a = $this->category('A');
        $b = $this->category('B');
        $ga = $this->group('Аа', 1, $a);
        $gb = $this->group('Бб', 2, $b);

        $list = Livewire::test(ListBoardGroups::class);
        $this->assertCount(2, $list->instance()->getTableRecords(), 'the rest is not a row of the list, so there is nothing to grab');

        $list->call('reorderTable', ['other', $gb->id, $ga->id]);
        $list->call('reorderTable', [$gb->id, 'other', $ga->id]);
        $list->call('reorderTable', [$gb->id, $ga->id, 'other']);

        $this->assertSame(['Бб', 'Аа', 'Все інше'], $this->tabNames(), 'the rest is last whatever the request said');
        $this->assertSame(2, BoardGroup::count());
        $this->assertSame(0, BoardGroup::where('name', 'Все інше')->count());
        $this->assertSame(2, DB::table('board_groups')->whereIn('id', [$ga->id, $gb->id])->count());
    }

    public function test_no_number_of_order_is_left_in_the_form_or_the_list_and_a_new_tab_goes_last(): void
    {
        $a = $this->category('A');
        $b = $this->category('B');
        $this->group('Аа', 1, $a);
        $first = BoardGroup::first();

        Livewire::test(CreateBoardGroup::class)->assertFormFieldDoesNotExist('sort')->assertFormFieldExists('name');
        Livewire::test(EditBoardGroup::class, ['record' => $first->id])->assertFormFieldDoesNotExist('sort');
        $columns = array_keys(Livewire::test(ListBoardGroups::class)->instance()->getTable()->getColumns());
        $this->assertNotContains('sort', $columns);

        Livewire::test(CreateBoardGroup::class)
            ->fillForm(['name' => 'Бб', 'categories' => [$b->id]])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame(['Аа', 'Бб', 'Все інше'], $this->tabNames());

        Livewire::test(EditBoardGroup::class, ['record' => $first->id])->fillForm(['name' => 'Аа2'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(1, (int) $first->fresh()->sort, 'saving the form does not move the tab');
    }

    public function test_models_are_dragged_inside_a_tab_and_the_board_draws_the_columns_in_that_order(): void
    {
        $tents = $this->category('Палатки');
        $x = $this->model('Альфа', $tents);
        $y = $this->model('Браво', $tents);
        $z = $this->model('Чарлі', $tents);
        $g = $this->group('Намети', 1, $tents);
        $this->assertSame([$x->id, $y->id, $z->id], $this->boardOrder((string) $g->id), 'by name until someone places them');

        Livewire::test(BoardModelOrder::class)->set('tab', (string) $g->id)->call('reorderTable', [$z->id, $x->id, $y->id]);

        $this->assertSame([1, 2, 3], [DB::table('catalogue_products')->where('id', $z->id)->value('board_sort'), DB::table('catalogue_products')->where('id', $x->id)->value('board_sort'), DB::table('catalogue_products')->where('id', $y->id)->value('board_sort')]);
        $this->assertSame([$z->id, $x->id, $y->id], $this->boardOrder((string) $g->id));

        $html = Livewire::test(OccupancyBoard::class)->set('month', '2026-10')->set('group', (string) $g->id)->html();
        $this->assertLessThan(strpos($html, 'Альфа'), strpos($html, 'Чарлі'));
        $this->assertLessThan(strpos($html, 'Браво'), strpos($html, 'Альфа'));
    }

    public function test_a_model_without_a_place_goes_after_the_placed_ones_by_name_and_the_list_says_so(): void
    {
        $tents = $this->category('Палатки');
        $unplacedA = $this->model('Альфа', $tents);
        $unplacedB = $this->model('Бета', $tents);
        $placedLate = $this->model('Яблуко', $tents, 2);
        $placedFirst = $this->model('Ящірка', $tents, 1);
        $g = $this->group('Намети', 1, $tents);

        $this->assertSame([$placedFirst->id, $placedLate->id, $unplacedA->id, $unplacedB->id], $this->boardOrder((string) $g->id));

        $page = Livewire::test(BoardModelOrder::class)->set('tab', (string) $g->id);
        $page->assertSee('за назвою');
        $this->assertSame([$placedFirst->id, $placedLate->id, $unplacedA->id, $unplacedB->id], $page->instance()->getTableRecords()->pluck('id')->all());
        $this->assertSame(2, DB::table('catalogue_products')->whereNull('board_sort')->count(), 'opening the list invents no order');
    }

    public function test_dragging_reaches_only_the_models_of_the_open_tab_and_moves_no_category(): void
    {
        $tents = $this->category('Палатки');
        $bags = $this->category('Спальники');
        $tent = $this->model('Намет', $tents);
        $tent2 = $this->model('Намет2', $tents);
        $bag = $this->model('Спальник', $bags, 7);
        $loose = $this->model('Без групи', null);
        $gt = $this->group('Намети', 1, $tents);
        $this->group('Спальники', 2, $bags);
        $links = DB::table('board_group_categories')->orderBy('id')->get()->all();
        $cats = DB::table('catalogue_products')->orderBy('id')->pluck('catalogue_category_id', 'id')->all();

        Livewire::test(BoardModelOrder::class)->set('tab', (string) $gt->id)->call('reorderTable', [$bag->id, $loose->id, $tent2->id, $tent->id]);

        $this->assertSame(7, (int) DB::table('catalogue_products')->where('id', $bag->id)->value('board_sort'), 'a model of another tab is left alone');
        $this->assertNull(DB::table('catalogue_products')->where('id', $loose->id)->value('board_sort'));
        $this->assertSame([$tent2->id, $tent->id], collect($this->boardOrder((string) $gt->id))->all());
        $this->assertEquals($links, DB::table('board_group_categories')->orderBy('id')->get()->all(), 'no category changed group');
        $this->assertSame($cats, DB::table('catalogue_products')->orderBy('id')->pluck('catalogue_category_id', 'id')->all());

        Livewire::test(BoardModelOrder::class)->set('tab', OccupancyGrid::OTHER)->call('reorderTable', [$loose->id]);
        $this->assertSame(1, (int) DB::table('catalogue_products')->where('id', $loose->id)->value('board_sort'), 'the models of the rest can be placed too');
    }

    public function test_dragging_costs_one_update_and_the_board_stays_at_nine_queries(): void
    {
        $tents = $this->category('Палатки');
        $ids = collect(range(1, 6))->map(fn ($i) => $this->model("М{$i}", $tents)->id)->all();
        $g = $this->group('Намети', 1, $tents);
        $page = Livewire::test(BoardModelOrder::class)->set('tab', (string) $g->id);

        $log = [];
        DB::listen(function ($q) use (&$log) {
            $log[] = $q->sql;
        });
        $page->call('reorderTable', array_reverse($ids));
        $updates = array_values(array_filter($log, fn ($s) => str_starts_with($s, 'update')));
        $this->assertCount(1, $updates, 'one UPDATE for any number of models');
        $this->assertStringContainsString('catalogue_products', $updates[0]);

        $log = [];
        app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'), [], false, null);
        $this->assertCount(9, $log, 'the board did not get dearer for the order');
    }

    public function test_only_the_board_and_the_screens_that_set_the_order_read_it(): void
    {
        $scan = function (string $needle): array {
            $found = [];
            foreach ((new Finder)->files()->in([base_path('app'), base_path('resources'), base_path('routes')])->name(['*.php', '*.js']) as $file) {
                if (str_contains($file->getContents(), $needle)) {
                    $found[] = str_replace(base_path().'/', '', $file->getPathname());
                }
            }
            sort($found);

            return $found;
        };

        $this->assertSame([
            'app/Modules/Rental/Availability/OccupancyGrid.php',
            'app/Modules/Rental/Filament/Resources/BoardGroups/Pages/BoardModelOrder.php',
        ], $scan('board_sort'), 'the order of the models is for the board and the screen that sets it');

        $this->assertSame([
            'app/Modules/Rental/Availability/OccupancyGrid.php',
            'app/Modules/Rental/Filament/Resources/BoardGroups/BoardGroupResource.php',
            'app/Modules/Rental/Models/BoardGroup.php',
        ], $scan('board_group'), 'groups and their order: the board and the screen that declares them');
    }

    public function test_groups_categories_and_names_are_untouched_by_ordering(): void
    {
        $tents = $this->category('Палатки');
        $m = $this->model('Альфа', $tents);
        $n = $this->model('Браво', $tents);
        $g = $this->group('Намети', 1, $tents);
        $before = [CatalogueCategory::count(), DB::table('catalogue_category_product')->count(), CatalogueProduct::count(), BoardGroup::count(),
            DB::table('catalogue_products')->whereNotNull('short_name')->count(), DB::table('catalogue_product_translations')->count(), DB::table('board_group_categories')->count()];

        Livewire::test(ListBoardGroups::class)->call('reorderTable', [$g->id]);
        Livewire::test(BoardModelOrder::class)->set('tab', (string) $g->id)->call('reorderTable', [$n->id, $m->id]);

        $this->assertSame($before, [CatalogueCategory::count(), DB::table('catalogue_category_product')->count(), CatalogueProduct::count(), BoardGroup::count(),
            DB::table('catalogue_products')->whereNotNull('short_name')->count(), DB::table('catalogue_product_translations')->count(), DB::table('board_group_categories')->count()]);
    }
}
