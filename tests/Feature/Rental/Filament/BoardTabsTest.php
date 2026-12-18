<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\CreateBoardGroup;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\EditBoardGroup;
use App\Modules\Rental\Models\BoardGroup;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-109: the tabs of the occupancy board. A group is a view: it divides the board, it is declared by
 * a person, and "Все інше" is derived and last.
 */
class BoardTabsTest extends TestCase
{
    use CreatesRealOrder;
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
        $c = CatalogueCategory::create(['parent_id' => $parent?->id, 'sort' => 1, 'is_active' => true, 'slug' => str($name)->slug()->toString() ?: 'c'.random_int(1, 99999)]);
        CatalogueCategoryTranslation::create(['catalogue_category_id' => $c->id, 'locale' => 'ru', 'name' => $name]);

        return $c;
    }

    /** A tracked model with one unit, in a category (or none), with a booking in the month so it is on the board. */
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
    private function ids(?string $tab, ?int $category = null): array
    {
        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'), $category === null ? [] : [$category], false, $tab);

        return collect($grid['groups'])->flatMap(fn ($g) => $g['models'])->pluck('product_id')->all();
    }

    public function test_the_board_shows_the_declared_groups_as_tabs_in_order_and_the_rest_is_last(): void
    {
        $tents = $this->category('Палатки');
        $bags = $this->category('Спальники');
        $mats = $this->category('Килимки');
        $tent = $this->model('tent', $tents);
        $bag = $this->model('bag', $bags);
        $mat = $this->model('mat', $mats);
        $this->group('Спальники-вкладка', 20, $bags);
        $this->group('Намети-вкладка', 10, $tents);

        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'));
        $this->assertSame(['Намети-вкладка', 'Спальники-вкладка', 'Все інше'], array_column($grid['tabs'], 'name'));
        $this->assertSame('other', $grid['tabs'][2]['key']);
        $this->assertSame($grid['tabs'][0]['key'], $grid['tab'], 'the first tab opens by default');
        $this->assertSame([$tent->id], $this->ids($grid['tabs'][0]['key']));
        $this->assertSame([$bag->id], $this->ids($grid['tabs'][1]['key']));
        $this->assertSame([$mat->id], $this->ids('other'));

        $html = Livewire::test(OccupancyBoard::class)->set('month', '2026-10')->html();
        $this->assertLessThan(strpos($html, 'Спальники-вкладка'), strpos($html, 'Намети-вкладка'));
        $this->assertLessThan(strpos($html, 'Все інше'), strpos($html, 'Спальники-вкладка'));
        $this->assertSame(3, substr_count($html, 'data-occ="tab"'));
    }

    public function test_a_category_in_no_group_falls_into_the_rest_and_a_product_without_category_too(): void
    {
        $tents = $this->category('Палатки');
        $loose = $this->category('Окремі речі');
        $this->model('tent', $tents);
        $a = $this->model('loose-a', $loose);
        $b = $this->model('nowhere', null);
        $g = $this->group('Намети', 1, $tents);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->ids('other'));
        $this->assertNotContains($a->id, $this->ids((string) $g->id));

        $page = Livewire::test(OccupancyBoard::class)->set('month', '2026-10')->set('group', 'other');
        $page->assertSeeHtml('data-occ="band">Окремі речі</th>')->assertSeeHtml('data-occ="band">Без категорії</th>');
    }

    public function test_the_rest_is_always_the_last_tab_and_empty_when_everything_is_laid_out(): void
    {
        $tents = $this->category('Палатки');
        $this->model('tent', $tents);
        $this->group('Намети', 1, $tents);

        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'));
        $this->assertSame('other', end($grid['tabs'])['key'], 'it is there, though nothing is left for it');
        $this->assertSame([], $this->ids('other'));
        $this->assertSame(0, DB::table('board_groups')->where('name', 'Все інше')->count(), 'and it is not a row');

        Livewire::test(OccupancyBoard::class)->set('month', '2026-10')->set('group', 'other')->assertSeeHtml('data-occ="empty"');
    }

    public function test_a_category_cannot_be_in_two_groups(): void
    {
        $tents = $this->category('Палатки');
        $spare = $this->category('Інше');
        $first = $this->group('Намети', 1, $tents);
        $second = $this->group('Ще намети', 2, $spare);

        try {
            $second->categories()->attach($tents->id);
            $this->fail('the database let a category into two groups');
        } catch (QueryException $e) {
            $this->assertSame(1, DB::table('board_group_categories')->where('catalogue_category_id', $tents->id)->count());
        }

        Livewire::test(CreateBoardGroup::class)
            ->fillForm(['name' => 'Дубль', 'sort' => 3, 'categories' => [$tents->id]])
            ->call('create')
            ->assertHasFormErrors(['categories']);
        $this->assertSame(0, BoardGroup::where('name', 'Дубль')->count());

        Livewire::test(EditBoardGroup::class, ['record' => $first->id])
            ->fillForm(['categories' => [$tents->id, $spare->id]])
            ->call('save')
            ->assertHasFormErrors(['categories']);
    }

    public function test_one_form_declares_a_group_of_five_categories_and_changes_nothing_else(): void
    {
        $cats = collect(['1-м', '2-м', '3-м', '4-м', 'кемпинг'])->map(fn ($n) => $this->category($n));
        $product = $this->model('tent', $cats[0]);
        $before = [CatalogueCategory::count(), DB::table('catalogue_category_product')->count(), $product->fresh()->catalogue_category_id];

        Livewire::test(CreateBoardGroup::class)
            ->fillForm(['name' => 'Намети', 'sort' => 1, 'categories' => $cats->pluck('id')->all()])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(5, DB::table('board_group_categories')->count());
        $this->assertSame(1, BoardGroup::count());
        $this->assertSame($before, [CatalogueCategory::count(), DB::table('catalogue_category_product')->count(), $product->fresh()->catalogue_category_id]);

        $group = BoardGroup::first();
        $group->delete();
        $this->assertSame(0, DB::table('board_group_categories')->count(), 'deleting a group frees its categories');
        $this->assertSame($before, [CatalogueCategory::count(), DB::table('catalogue_category_product')->count(), $product->fresh()->catalogue_category_id]);
    }

    public function test_with_no_group_declared_the_board_works_as_before_and_says_so(): void
    {
        $a = $this->model('a', $this->category('Палатки'));
        $b = $this->model('b', $this->category('Рюкзаки'));

        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'));
        $this->assertSame([], $grid['tabs']);
        $this->assertNull($grid['tab']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->ids(null));
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->ids('5'), 'a tab key means nothing while no group exists');

        Livewire::test(OccupancyBoard::class)->set('month', '2026-10')
            ->assertSeeHtml('data-occ="no-tabs"')
            ->assertSee(OccupancyBoard::NO_TABS)
            ->assertDontSeeHtml('data-occ="tab"');
    }

    public function test_the_category_filter_narrows_inside_the_tab(): void
    {
        $tents = $this->category('Палатки');
        $kemp = $this->category('Кемпинг', $tents);
        $bags = $this->category('Спальники');
        $a = $this->model('a', $tents);
        $b = $this->model('b', $kemp);
        $c = $this->model('c', $bags);
        $g = $this->group('Намети', 1, $tents, $kemp);
        $key = (string) $g->id;

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->ids($key));
        $this->assertSame([$b->id], $this->ids($key, $kemp->id), 'narrowed inside the tab');
        $this->assertSame([], $this->ids($key, $bags->id), 'a category of another tab gives nothing here, it does not pull the other tab in');
        $this->assertSame([$c->id], $this->ids('other', $bags->id));

        Livewire::test(OccupancyBoard::class)->set('month', '2026-10')->set('group', $key)->set('categories', [(string) $kemp->id])
            ->assertSeeHtml('data-occ="band">Кемпинг</th>')
            ->assertDontSeeHtml('data-occ="band">Палатки</th>')
            ->assertDontSeeHtml('data-occ="band">Спальники</th>');
    }

    public function test_an_unknown_tab_falls_back_to_the_first_and_the_url_carries_the_tab(): void
    {
        $tents = $this->category('Палатки');
        $this->model('a', $tents);
        $g = $this->group('Намети', 1, $tents);

        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'), [], false, '999');
        $this->assertSame((string) $g->id, $grid['tab']);

        $page = Livewire::test(OccupancyBoard::class)->set('month', '2026-10')->set('group', 'other');
        $this->assertStringContainsString('group=other', $page->instance()->monthUrl(1));
    }

    public function test_the_number_of_queries_does_not_depend_on_the_number_of_groups(): void
    {
        $count = function (): int {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'), [], false, null);

            return $n;
        };

        $first = $this->category('K0');
        $this->model('m0', $first);
        $this->group('G0', 0, $first);
        $one = $count();

        for ($i = 1; $i <= 6; $i++) {
            $c = $this->category("K{$i}");
            $this->model("m{$i}", $c);
            $this->group("G{$i}", $i, $c);
        }
        $this->group('Порожня', 99);
        $many = $count();

        $this->assertSame($one, $many);
        $this->assertSame(9, $many);
    }
}
