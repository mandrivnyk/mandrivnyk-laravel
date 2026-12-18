<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\BoardModelOrder;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\CreateBoardGroup;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\EditBoardGroup;
use App\Modules\Rental\Models\BoardGroup;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Providers\AppServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use ReflectionClass;
use Tests\TestCase;

/**
 * P-115: a declared category brings its whole subtree; a product is in the tab of its nearest declared ancestor.
 */
class BoardTabsSubtreeTest extends TestCase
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

    private function category(string $name, ?CatalogueCategory $parent = null): CatalogueCategory
    {
        $c = CatalogueCategory::create(['parent_id' => $parent?->id, 'sort' => 1, 'is_active' => true, 'slug' => str($name)->slug()->toString().random_int(1, 99999)]);
        CatalogueCategoryTranslation::create(['catalogue_category_id' => $c->id, 'locale' => 'ru', 'name' => $name]);

        return $c;
    }

    private function model(string $slug, ?CatalogueCategory $category): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => true]);
        if ($category !== null) {
            $p->categories()->attach($category->id);
            $p->update(['catalogue_category_id' => $category->id]);
        }
        FleetUnit::create([
            'catalogue_product_id' => $p->id, 'inventory_no' => strtoupper($slug).'-1', 'condition_note' => null,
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

    /** @return list<int> */
    private function ids(string $tab, ?int $category = null): array
    {
        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'), $category === null ? [] : [$category], false, $tab);

        return collect($grid['groups'])->flatMap(fn ($g) => $g['models'])->pluck('product_id')->sort()->values()->all();
    }

    public function test_a_declared_category_brings_its_products_at_any_depth(): void
    {
        $root = $this->category('Прокат палаток');
        $mid = $this->category('2-м палатки', $root);
        $leaf = $this->category('кемпинговые', $mid);
        $a = $this->model('a', $root);
        $b = $this->model('b', $mid);
        $c = $this->model('c', $leaf);
        $other = $this->model('d', $this->category('Рюкзаки'));
        $g = $this->group('Намети', 1, $root);

        $this->assertSame([$a->id, $b->id, $c->id], $this->ids((string) $g->id));
        $this->assertSame([$other->id], $this->ids('other'));
    }

    public function test_the_nearest_declared_ancestor_wins(): void
    {
        $root = $this->category('Прокат палаток');
        $kemp = $this->category('кемпинговые', $root);
        $deep = $this->category('кемпинговые 6-м', $kemp);
        $a = $this->model('a', $root);
        $b = $this->model('b', $kemp);
        $c = $this->model('c', $deep);
        $tents = $this->group('Намети', 1, $root);
        $misc = $this->group('Різне', 2, $kemp);

        $this->assertSame([$a->id], $this->ids((string) $tents->id));
        $this->assertSame([$b->id, $c->id], $this->ids((string) $misc->id), 'the subcategory and its own subtree go to the nearer group');
        $this->assertSame([], $this->ids('other'));
    }

    public function test_a_product_is_in_exactly_one_tab(): void
    {
        $root = $this->category('Прокат палаток');
        $kemp = $this->category('кемпинговые', $root);
        $deep = $this->category('кемпинговые 6-м', $kemp);
        $bags = $this->category('Спальники');
        $bagKid = $this->category('Спальники зимові', $bags);
        $loose = $this->category('Окремі');
        foreach ([[$root, 1], [$kemp, 1], [$deep, 2], [$bags, 1], [$bagKid, 1], [$loose, 2]] as $i => [$cat, $n]) {
            for ($k = 0; $k < $n; $k++) {
                $this->model("m{$i}-{$k}", $cat);
            }
        }
        $this->model('nowhere', null);
        $this->group('Намети', 1, $root);
        $this->group('Різне', 2, $kemp);
        $this->group('Спальники', 3, $bags);

        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'));
        $all = [];
        foreach ($grid['tabs'] as $tab) {
            $all = array_merge($all, $this->ids($tab['key']));
        }
        $this->assertCount(CatalogueProduct::count(), $all, 'the sum over the tabs is the number of models');
        $this->assertSame($all, array_values(array_unique($all)), 'no model twice');
    }

    public function test_the_rest_holds_only_what_has_no_declared_ancestor(): void
    {
        $root = $this->category('Прокат палаток');
        $kid = $this->category('кемпинговые', $root);
        $free = $this->category('Окремі');
        $freeKid = $this->category('Окремі діти', $free);
        $this->model('a', $kid);
        $b = $this->model('b', $free);
        $c = $this->model('c', $freeKid);
        $d = $this->model('d', null);
        $this->group('Намети', 1, $root);

        $this->assertSame([$b->id, $c->id, $d->id], $this->ids('other'));
    }

    public function test_a_tab_without_any_product_says_so(): void
    {
        $root = $this->category('Прокат палаток');
        $this->category('кемпинговые', $root);
        $this->model('b', $this->category('Рюкзаки'));
        $g = $this->group('Намети', 1, $root);

        $this->assertSame([], $this->ids((string) $g->id));
        Livewire::test(OccupancyBoard::class)->set('month', '2026-10')->set('group', (string) $g->id)
            ->assertSeeHtml('data-occ="empty"')->assertSee('На цій вкладці');
    }

    public function test_the_category_filter_inside_a_tab_still_takes_the_subtree(): void
    {
        $root = $this->category('Прокат палаток');
        $mid = $this->category('2-м', $root);
        $leaf = $this->category('2-м кемп', $mid);
        $a = $this->model('a', $root);
        $b = $this->model('b', $mid);
        $c = $this->model('c', $leaf);
        $g = $this->group('Намети', 1, $root);

        $this->assertSame([$b->id, $c->id], $this->ids((string) $g->id, $mid->id));
        $this->assertSame([$a->id, $b->id, $c->id], $this->ids((string) $g->id, $root->id));
    }

    public function test_a_group_of_categories_from_different_branches_gathers_them_all(): void
    {
        $tents = $this->category('Палатки');
        $tentKid = $this->category('Палатки малі', $tents);
        $water = $this->category('Водне');
        $waterKid = $this->category('Водне діти', $water);
        $a = $this->model('a', $tentKid);
        $b = $this->model('b', $waterKid);
        $c = $this->model('c', $this->category('Інше'));
        $g = $this->group('Різне', 1, $tentKid, $water);

        $this->assertSame([$a->id, $b->id], $this->ids((string) $g->id));
        $this->assertSame([$c->id], $this->ids('other'));
    }

    public function test_the_order_screen_lists_the_same_models_as_the_tab(): void
    {
        $root = $this->category('Прокат палаток');
        $kemp = $this->category('кемпинговые', $root);
        $deep = $this->category('кемпинговые 6-м', $kemp);
        $a = $this->model('a', $root);
        $b = $this->model('b', $deep);
        $c = $this->model('c', $this->category('Рюкзаки'));
        $tents = $this->group('Намети', 1, $root);
        $misc = $this->group('Різне', 2, $kemp);

        $of = fn (string $tab) => CatalogueProduct::query()->tap(fn ($q) => BoardGroupResource::scopeToTab($q, $tab))->pluck('id')->sort()->values()->all();
        $this->assertSame([$a->id], $of((string) $tents->id));
        $this->assertSame([$b->id], $of((string) $misc->id));
        $this->assertSame([$c->id], $of('other'));

        Livewire::test(BoardModelOrder::class)->set('tab', (string) $misc->id)->assertCanSeeTableRecords(collect([$b]))->assertCanNotSeeTableRecords(collect([$a, $c]));
    }

    public function test_the_hint_no_longer_says_to_pick_subcategories_separately(): void
    {
        $group = $this->group('Намети', 1);

        foreach ([Livewire::test(CreateBoardGroup::class), Livewire::test(EditBoardGroup::class, ['record' => $group->id])] as $page) {
            $page->assertDontSee('Підкатегорії треба обирати окремо')
                ->assertSee('Вкладка бере й усі підкатегорії')
                ->assertSee('Категорія може бути лише в одній вкладці')
                ->assertSee('Товар від цього не змінює категорії');
        }
    }

    public function test_the_titles_say_the_accusative(): void
    {
        $group = $this->group('Намети', 1);

        $edit = Livewire::test(EditBoardGroup::class, ['record' => $group->id]);
        $this->assertSame('Змінити вкладку дошки', (string) $edit->instance()->getTitle());
        $this->assertSame('Створити вкладку дошки', (string) Livewire::test(CreateBoardGroup::class)->instance()->getTitle());
        $this->assertStringNotContainsString('Вкладка Дошки', (string) $edit->instance()->getTitle());
    }

    public function test_the_category_list_takes_the_window_height_with_a_floor_and_is_scoped(): void
    {
        $css = file_get_contents(resource_path('css/filament/rental/board-groups.css'));
        $this->assertStringContainsString('.rental-board-group-categories .fi-dropdown-panel', $css);
        $this->assertStringContainsString('max-height: max(15rem, calc(100vh - 25rem))', $css);
        $this->assertSame('css/filament/rental/board-groups.css', (new ReflectionClass(AppServiceProvider::class))->getConstant('ADMIN_STYLESHEETS')['rental-board-groups']);

        Livewire::test(CreateBoardGroup::class)->assertSeeHtml('rental-board-group-categories');
    }

    public function test_the_queries_do_not_depend_on_the_depth_of_the_tree(): void
    {
        $count = function (): int {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'), [], false, null);

            return $n;
        };

        $root = $this->category('R');
        $this->model('m0', $root);
        $this->group('G', 1, $root);
        $shallow = $count();

        $parent = $root;
        for ($i = 1; $i <= 8; $i++) {
            $parent = $this->category("L{$i}", $parent);
            $this->model("m{$i}", $parent);
        }
        $deep = $count();

        $this->assertSame($shallow, $deep);
        $this->assertSame(9, $deep);
    }
}
