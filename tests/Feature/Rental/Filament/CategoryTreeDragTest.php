<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\RentalCatalogue;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\CreateCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * docs/tasks/P-134-category-tree-drag.md: the order of sibling categories is
 * set by dragging in the tree, not by typing a number. The browser sends the
 * new order of one `<ul>` to `RentalCatalogue::reorderCategories()`; these
 * tests drive that method with exactly what the browser would send, including
 * what a drop into someone else's list would send.
 */
class CategoryTreeDragTest extends TestCase
{
    use AssertsNotificationBody;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->actingAs(User::factory()->create());
    }

    private function makeCategory(string $name, ?int $parentId = null, int $sort = 0): CatalogueCategory
    {
        $category = CatalogueCategory::create([
            'parent_id' => $parentId,
            'sort' => $sort,
            'is_active' => true,
            'slug' => 'c-'.uniqid(),
        ]);

        CatalogueCategoryTranslation::create([
            'catalogue_category_id' => $category->id,
            'locale' => 'ru',
            'name' => $name,
        ]);

        return $category;
    }

    /**
     * @return list<int>
     */
    private function sortOf(array $categories): array
    {
        return array_map(fn (CatalogueCategory $c): int => (int) $c->fresh()->sort, $categories);
    }

    public function test_dragging_siblings_writes_the_new_order_into_sort(): void
    {
        $a = $this->makeCategory('Альфа', null, 1);
        $b = $this->makeCategory('Бета', null, 2);
        $c = $this->makeCategory('Гама', null, 3);

        Livewire::test(RentalCatalogue::class)->call('reorderCategories', null, [$c->id, $a->id, $b->id]);

        $this->assertSame([2, 3, 1], $this->sortOf([$a, $b, $c]));
    }

    public function test_the_new_order_is_there_after_a_reload(): void
    {
        $a = $this->makeCategory('Альфа', null, 1);
        $b = $this->makeCategory('Бета', null, 2);
        $c = $this->makeCategory('Гама', null, 3);

        Livewire::test(RentalCatalogue::class)->call('reorderCategories', null, [$c->id, $a->id, $b->id]);

        // A fresh component and a real HTTP request: nothing carried over.
        Livewire::test(RentalCatalogue::class)->assertSeeInOrder(['Гама', 'Альфа', 'Бета']);

        $html = $this->actingAs(User::factory()->staff()->create())->get(RentalCatalogue::getUrl())->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'Альфа'), strpos($html, 'Гама'));
        $this->assertLessThan(strpos($html, 'Бета'), strpos($html, 'Альфа'));
    }

    public function test_reordering_children_touches_only_that_parents_children(): void
    {
        $p1 = $this->makeCategory('Перший', null, 1);
        $p2 = $this->makeCategory('Другий', null, 2);
        $x = $this->makeCategory('X', $p1->id, 1);
        $y = $this->makeCategory('Y', $p1->id, 2);
        $z = $this->makeCategory('Z', $p2->id, 7);

        Livewire::test(RentalCatalogue::class)->call('reorderCategories', $p1->id, [$y->id, $x->id]);

        $this->assertSame([2, 1], $this->sortOf([$x, $y]));
        $this->assertSame([1, 2], $this->sortOf([$p1, $p2]), 'roots untouched');
        $this->assertSame([7], $this->sortOf([$z]), 'the other parent\'s child untouched');
        $this->assertSame($p1->id, $x->fresh()->parent_id);
    }

    public function test_a_row_dropped_into_another_parents_list_is_refused_and_keeps_its_parent(): void
    {
        $p1 = $this->makeCategory('Перший', null, 1);
        $p2 = $this->makeCategory('Другий', null, 2);
        $x = $this->makeCategory('X', $p1->id, 1);
        $y = $this->makeCategory('Y', $p1->id, 2);
        $z = $this->makeCategory('Z', $p2->id, 1);

        // What the browser would send if X were dropped into P2's list.
        $component = Livewire::test(RentalCatalogue::class)
            ->call('reorderCategories', $p2->id, [$x->id, $z->id])
            ->assertNotified('Порядок не змінено');

        $this->assertSame($p1->id, $x->fresh()->parent_id);
        $this->assertSame($p2->id, $z->fresh()->parent_id);
        $this->assertSame([1, 2, 1], $this->sortOf([$x, $y, $z]));

        // The same drop seen from the source list: X gone from it, Y alone.
        $component->call('reorderCategories', $p1->id, [$y->id]);
        $this->assertSame($p1->id, $x->fresh()->parent_id);
        $this->assertSame([1, 2], $this->sortOf([$x, $y]));

        // And a drop into the root list.
        $component->call('reorderCategories', null, [$p1->id, $p2->id, $x->id]);
        $this->assertSame($p1->id, $x->fresh()->parent_id);
        $this->assertSame([1, 2], $this->sortOf([$p1, $p2]));
    }

    public function test_a_stale_or_malformed_list_is_refused_too(): void
    {
        $a = $this->makeCategory('Альфа', null, 1);
        $b = $this->makeCategory('Бета', null, 2);

        $component = Livewire::test(RentalCatalogue::class);

        foreach ([[$b->id], [$b->id, $a->id, 999999], [$b->id, $b->id, $a->id], [$b->id, 'drop table', $a->id], []] as $payload) {
            $component->call('reorderCategories', null, $payload);
        }

        $this->assertSame([1, 2], $this->sortOf([$a, $b]));
    }

    public function test_the_sort_number_is_gone_from_the_category_form(): void
    {
        $category = $this->makeCategory('Альфа', null, 5);

        Livewire::test(CreateCatalogueCategory::class)->assertFormFieldDoesNotExist('sort')->assertFormFieldExists('slug');
        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])->assertFormFieldDoesNotExist('sort');
    }

    public function test_equal_or_zero_sort_keeps_the_sort_then_id_rule(): void
    {
        $first = $this->makeCategory('Створена перша', null, 0);
        $second = $this->makeCategory('Ця раніше за назвою', null, 0);
        $third = $this->makeCategory('Третя', null, 0);
        $early = $this->makeCategory('Ранній номер', null, 0);
        $early->update(['sort' => 0]);
        $later = $this->makeCategory('Пізніший номер', null, 5);

        // Name would put 'Ця раніше...' after 'Третя'; id puts it second.
        Livewire::test(RentalCatalogue::class)->assertSeeInOrder([
            'Створена перша', 'Ця раніше за назвою', 'Третя', 'Ранній номер', 'Пізніший номер',
        ]);

        // Dragging a tied group turns it into distinct 1..n.
        Livewire::test(RentalCatalogue::class)
            ->call('reorderCategories', null, [$third->id, $first->id, $second->id, $later->id, $early->id]);

        $this->assertSame([1, 2, 3, 4, 5], $this->sortOf([$third, $first, $second, $later, $early]));
    }

    public function test_the_write_does_not_inherit_the_trees_order_by_and_costs_two_queries(): void
    {
        $siblings = [];
        for ($i = 0; $i < 19; $i++) {
            $siblings[] = $this->makeCategory("Сестра {$i}", null, 0);
        }

        $ids = array_reverse(array_map(fn (CatalogueCategory $c): int => $c->id, $siblings));
        $page = Livewire::test(RentalCatalogue::class);

        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });

        // The method itself, without the re-render Livewire adds after it.
        $page->instance()->reorderCategories(null, $ids);

        $this->assertCount(2, $sql, implode("\n", $sql));
        $this->assertStringStartsWith('select', $sql[0]);
        $this->assertStringStartsWith('update', $sql[1]);
        $this->assertStringNotContainsStringIgnoringCase('order by', $sql[1]);
        $this->assertSame(range(1, 19), DB::table('catalogue_categories')->orderBy('id', 'desc')->pluck('sort')->all());
    }

    private const OLD_STAMP = '2020-01-01 00:00:00';

    /**
     * @param  list<CatalogueCategory>  $categories
     * @return list<string>
     */
    private function stampsOf(array $categories): array
    {
        return array_map(fn (CatalogueCategory $c): string => (string) DB::table('catalogue_categories')->where('id', $c->id)->value('updated_at'), $categories);
    }

    private function ageEverything(): void
    {
        DB::table('catalogue_categories')->update(['updated_at' => self::OLD_STAMP]);
    }

    public function test_a_reorder_moves_updated_at_of_the_reordered_rows_and_only_of_them(): void
    {
        $p1 = $this->makeCategory('Перший', null, 1);
        $p2 = $this->makeCategory('Другий', null, 2);
        $x = $this->makeCategory('X', $p1->id, 1);
        $y = $this->makeCategory('Y', $p1->id, 2);
        $z = $this->makeCategory('Z', $p2->id, 1);
        $this->ageEverything();

        Livewire::test(RentalCatalogue::class)->call('reorderCategories', $p1->id, [$y->id, $x->id]);

        foreach ($this->stampsOf([$x, $y]) as $stamp) {
            $this->assertGreaterThan(self::OLD_STAMP, $stamp, 'reordered row must carry a new updated_at');
        }
        $this->assertSame(
            array_fill(0, 3, self::OLD_STAMP),
            $this->stampsOf([$p1, $p2, $z]),
            'roots and the other parent\'s child are not touched'
        );
    }

    public function test_a_refused_drag_writes_nothing_at_all_so_updated_at_stays(): void
    {
        $p1 = $this->makeCategory('Перший', null, 1);
        $p2 = $this->makeCategory('Другий', null, 2);
        $x = $this->makeCategory('X', $p1->id, 1);
        $y = $this->makeCategory('Y', $p1->id, 2);
        $z = $this->makeCategory('Z', $p2->id, 1);
        $all = [$p1, $p2, $x, $y, $z];
        $this->ageEverything();

        $component = Livewire::test(RentalCatalogue::class);
        $component->call('reorderCategories', $p2->id, [$x->id, $z->id]);
        $component->call('reorderCategories', $p1->id, [$y->id]);
        $component->call('reorderCategories', null, [$p1->id, $p2->id, $x->id]);
        $component->call('reorderCategories', null, [$p2->id, 'drop table', $p1->id]);
        $component->call('reorderCategories', null, [$p2->id, $p2->id, $p1->id]);

        $this->assertSame(array_fill(0, 5, self::OLD_STAMP), $this->stampsOf($all));
    }

    public function test_the_page_marks_every_list_with_its_parent_and_gives_each_row_a_handle(): void
    {
        $root = $this->makeCategory('Корінь', null, 1);
        $child = $this->makeCategory('Дитина', $root->id, 1);

        $html = $this->actingAs(User::factory()->staff()->create())->get(RentalCatalogue::getUrl())->assertOk()->getContent();

        $this->assertStringContainsString('data-parent-id=""', $html);
        $this->assertStringContainsString('data-parent-id="'.$root->id.'"', $html);
        $this->assertSame(2, substr_count($html, 'draggable="true"'));
        $this->assertStringContainsString('reorderCategories', $html);
        $this->assertStringContainsString('data-category-id="'.$child->id.'"', $html);
    }

    public function test_a_whole_drag_request_costs_the_same_number_of_queries_for_3_and_for_30_siblings(): void
    {
        $measure = function (int $count): int {
            $ids = [];
            for ($i = 0; $i < $count; $i++) {
                $ids[] = $this->makeCategory("Рядок {$i}", null, $i + 1)->id;
            }

            $page = Livewire::test(RentalCatalogue::class);
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $page->call('reorderCategories', null, array_reverse(array_merge($ids)));

            return $queries;
        };

        $small = $measure(3);
        DB::table('catalogue_categories')->delete();
        $large = $measure(30);

        $this->assertGreaterThan(2, $small);
        $this->assertSame($small, $large, 'a drag must not cost more queries as the list grows');
    }

    /** P-211: the person reads where a category can go and how to move it to another parent. */
    public function test_a_refused_drop_tells_the_person_the_rule_and_the_way_to_change_the_parent(): void
    {
        $p1 = $this->makeCategory('Перший', null, 1);
        $p2 = $this->makeCategory('Другий', null, 2);
        $x = $this->makeCategory('X', $p1->id, 1);
        $z = $this->makeCategory('Z', $p2->id, 1);

        Livewire::test(RentalCatalogue::class)->call('reorderCategories', $p2->id, [$x->id, $z->id]);

        $this->assertNotificationBody('Порядок не змінено', 'лише серед сестер одного батька', 'змініть поле «Батьківська категорія»');
    }
}
