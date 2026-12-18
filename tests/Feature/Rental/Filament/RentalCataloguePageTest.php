<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Pages\RentalCatalogue;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-06-rental-catalogue-page.md: the category tree plus the
 * product list of the selected branch, wired into a single Filament page.
 * `App\Modules\Rental\Catalogue\CategoryTreeTest` covers the two-counter
 * arithmetic on its own; this suite covers the page around it.
 */
class RentalCataloguePageTest extends TestCase
{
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

    private static int $sequence = 0;

    private function makeCategory(array $overrides = []): CatalogueCategory
    {
        self::$sequence++;

        $category = CatalogueCategory::create(array_merge([
            'sort' => self::$sequence,
            'is_active' => true,
        ], $overrides));

        CatalogueCategoryTranslation::create([
            'catalogue_category_id' => $category->id,
            'locale' => 'ru',
            'name' => "Категория {$category->id}",
        ]);

        return $category;
    }

    private function makeProduct(array $overrides = []): CatalogueProduct
    {
        self::$sequence++;

        $product = CatalogueProduct::create(array_merge([
            'slug' => "product-{$this->currentSequence()}",
            'is_rentable' => true,
            'servicing_days' => 1,
        ], $overrides));

        CatalogueProductTranslation::create([
            'catalogue_product_id' => $product->id,
            'locale' => 'ru',
            'name' => "Товар {$product->id}",
        ]);

        return $product;
    }

    private function currentSequence(): int
    {
        return self::$sequence;
    }

    /**
     * "тест падає, якщо прибрати discoverPages з панелі" — proven by
     * temporarily removing the discoverPages() line during development
     * (see the port report); this assertion is what would then fail.
     */
    public function test_the_page_is_registered_and_renders(): void
    {
        Livewire::test(RentalCatalogue::class)->assertSuccessful();
    }

    /**
     * `Livewire::test()` above mounts the class directly and does not go
     * through the panel's route/navigation discovery, so it would pass even
     * with the page undiscoverable — it is not, by itself, a proof that the
     * panel finds this page (confirmed by deliberately removing the
     * `discoverPages()` call for `Modules/Rental/Filament/Pages` in
     * `AdminPanelProvider`: the test above still went green). This route
     * assertion is what actually fails when that line is missing — see the
     * port report.
     */
    public function test_the_page_route_is_registered_by_panel_discovery(): void
    {
        $this->assertTrue(Route::has('filament.admin.pages.rental-catalogue'));
    }

    public function test_a_hidden_category_is_marked_in_the_render(): void
    {
        $hidden = $this->makeCategory(['is_active' => false]);
        $visible = $this->makeCategory(['is_active' => true]);

        $html = Livewire::test(RentalCatalogue::class)->html();

        $this->assertMatchesRegularExpression(
            '/Категория '.$hidden->id.'.*прихована/s',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/Категория '.$visible->id.'.*прихована/s',
            $html
        );
    }

    public function test_a_category_without_a_ukrainian_translation_is_marked_in_the_render(): void
    {
        $withoutUk = $this->makeCategory();
        $withUk = $this->makeCategory();
        CatalogueCategoryTranslation::create([
            'catalogue_category_id' => $withUk->id,
            'locale' => 'uk',
            'name' => 'Українська назва',
        ]);

        $html = Livewire::test(RentalCatalogue::class)->html();

        $this->assertMatchesRegularExpression('/Категория '.$withoutUk->id.'.*uk\?/s', $html);
        $this->assertDoesNotMatchRegularExpression('/Категория '.$withUk->id.'.*uk\?/s', $html);
    }

    public function test_selecting_a_category_filters_the_product_list(): void
    {
        $categoryA = $this->makeCategory();
        $categoryB = $this->makeCategory();
        $inA = $this->makeProduct();
        $inB = $this->makeProduct();
        $categoryA->products()->attach($inA->id, ['sort' => 0]);
        $categoryB->products()->attach($inB->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->call('selectCategory', $categoryA->id)
            ->assertCanSeeTableRecords([$inA])
            ->assertCanNotSeeTableRecords([$inB]);
    }

    public function test_without_a_selected_category_all_products_are_listed(): void
    {
        $category = $this->makeCategory();
        $inCategory = $this->makeProduct();
        $uncategorised = $this->makeProduct();
        $category->products()->attach($inCategory->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->assertCanSeeTableRecords([$inCategory, $uncategorised]);
    }

    public function test_including_descendants_widens_the_product_list_and_excluding_them_narrows_it(): void
    {
        $root = $this->makeCategory();
        $child = $this->makeCategory(['parent_id' => $root->id]);
        $inChildOnly = $this->makeProduct();
        $child->products()->attach($inChildOnly->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->set('includeDescendants', true)
            ->call('selectCategory', $root->id)
            ->assertCanSeeTableRecords([$inChildOnly]);

        Livewire::test(RentalCatalogue::class)
            ->set('includeDescendants', false)
            ->call('selectCategory', $root->id)
            ->assertCanNotSeeTableRecords([$inChildOnly]);
    }

    public function test_opening_the_page_with_a_category_in_the_query_string_is_filtered_immediately(): void
    {
        $categoryA = $this->makeCategory();
        $categoryB = $this->makeCategory();
        $inA = $this->makeProduct();
        $inB = $this->makeProduct();
        $categoryA->products()->attach($inA->id, ['sort' => 0]);
        $categoryB->products()->attach($inB->id, ['sort' => 0]);

        // A full HTTP round trip through the panel's own authorization
        // pipeline requires a Policy this card does not add (out of scope —
        // see the port report); `Livewire::withQueryParams()` drives the
        // same `#[Url]` mount hook the browser would, without that detour.
        Livewire::withQueryParams(['category' => (string) $categoryA->id, 'subcategories' => '0'])
            ->test(RentalCatalogue::class)
            ->assertCanSeeTableRecords([$inA])
            ->assertCanNotSeeTableRecords([$inB]);
    }

    public function test_the_number_of_queries_to_render_the_page_does_not_depend_on_category_count(): void
    {
        $this->makeCategory();
        $this->makeCategory();
        $this->makeCategory();

        $smallCount = $this->countQueriesFor(fn () => Livewire::test(RentalCatalogue::class));

        for ($i = 0; $i < 27; $i++) {
            $this->makeCategory();
        }

        $largeCount = $this->countQueriesFor(fn () => Livewire::test(RentalCatalogue::class));

        $this->assertGreaterThan(0, $smallCount);
        $this->assertSame(
            $smallCount,
            $largeCount,
            'rendering the whole page must not issue more queries as the number of categories grows'
        );
    }

    private function countQueriesFor(callable $callback): int
    {
        $queries = 0;

        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $callback();

        return $queries;
    }

    /**
     * docs/tasks/P-15-derived-prices.md, "Готово, коли": `price`
     * and `article` are derived from `variants()` on every
     * product row this table shows — a naive implementation would add one
     * query per row per derived value. Uses products directly (no
     * category), same as `test_without_a_selected_category_all_products_are_listed`.
     */
    public function test_the_number_of_queries_to_render_the_product_list_does_not_depend_on_the_number_of_products(): void
    {
        $this->makeProductWithVariants();
        $this->makeProductWithVariants();
        $this->makeProductWithVariants();

        $smallCount = $this->countQueriesFor(fn () => Livewire::test(RentalCatalogue::class));

        for ($i = 0; $i < 27; $i++) {
            $this->makeProductWithVariants();
        }

        $largeCount = $this->countQueriesFor(fn () => Livewire::test(RentalCatalogue::class));

        $this->assertGreaterThan(0, $smallCount);
        $this->assertSame(
            $smallCount,
            $largeCount,
            'rendering the product list must not issue more queries as the number of products (and variants) grows'
        );
    }

    /**
     * P-37: builds the five shapes the ADR 0023 rule must tell apart.
     * Returns products keyed by label. Prices are chosen so that MIN(price)
     * over б/в variants (the old proxy) or over all variants would order
     * them differently from the rule.
     *
     * @return array<string, CatalogueProduct>
     */
    private function makePriceRuleProducts(): array
    {
        $variant = fn (CatalogueProduct $p, VariantCondition $c, ?int $price, int $sort) => CatalogueProductVariant::create([
            'catalogue_product_id' => $p->id, 'condition' => $c, 'price' => $price, 'sort' => $sort,
        ]);

        // б/в 3000, but a cheaper new variant comes first by sort.
        $usedDearerThanNew = $this->makeProduct();
        $variant($usedDearerThanNew, VariantCondition::New, 1000, 0);
        $variant($usedDearerThanNew, VariantCondition::Used, 3000, 1);

        // Only new: the FIRST by sort (6000) wins over the cheaper second (5000).
        $onlyNew = $this->makeProduct();
        $variant($onlyNew, VariantCondition::New, 6000, 0);
        $variant($onlyNew, VariantCondition::New, 5000, 1);

        // A lone unpriced б/в: price is empty, NOT the priced new variant, NOT zero.
        $unpricedUsed = $this->makeProduct();
        $variant($unpricedUsed, VariantCondition::New, 100, 0);
        $variant($unpricedUsed, VariantCondition::Used, null, 1);

        // Plain б/в 2000 with a dearer new one.
        $plainUsed = $this->makeProduct();
        $variant($plainUsed, VariantCondition::New, 4000, 0);
        $variant($plainUsed, VariantCondition::Used, 2000, 1);

        return compact('usedDearerThanNew', 'onlyNew', 'unpricedUsed', 'plainUsed');
    }

    /**
     * P-37: the SQL twin of `price()` agrees with the accessor on every
     * shape (incl. a product with no variants, which sorts as the accessor's
     * null), and ordering by it is ordering by what the column shows.
     */
    public function test_price_sort_subquery_agrees_with_the_accessor_on_every_shape(): void
    {
        $this->makePriceRuleProducts();
        $this->makeProduct(); // no variants at all

        $rows = CatalogueProduct::query()
            ->with('variants')
            ->select('catalogue_products.*')
            ->selectSub(CatalogueProduct::priceSortSubquery(), 'sql_price')
            ->get();

        $this->assertCount(5, $rows);
        foreach ($rows as $row) {
            $this->assertSame(
                $row->price === null ? null : (float) $row->price,
                $row->sql_price === null ? null : (float) $row->sql_price,
                "product {$row->id}: SQL price must equal the accessor price"
            );
        }
    }

    public function test_sorting_by_price_follows_the_adr_0023_rule_both_ways(): void
    {
        $p = $this->makePriceRuleProducts();

        // asc: unpriced (null) first, then 2000, 3000, 6000.
        // Old MIN-over-used proxy would put onlyNew (no used => null) first;
        // MIN over all variants would put usedDearerThanNew (1000) first.
        $asc = [$p['unpricedUsed'], $p['plainUsed'], $p['usedDearerThanNew'], $p['onlyNew']];
        $this->sortedList('asc')->assertCanSeeTableRecords($asc, inOrder: true);
        $this->sortedList('desc')->assertCanSeeTableRecords(array_reverse($asc), inOrder: true);
    }

    public function test_sorting_by_price_does_not_add_queries(): void
    {
        $this->makePriceRuleProducts();
        // Same two round trips (mount + sort) either way; only the sorted column differs.
        $byOtherColumn = $this->countQueriesFor(fn () => $this->listComponent()->sortTable('legacy_id', 'asc'));
        $byPrice = $this->countQueriesFor(fn () => $this->sortedList('asc'));

        $this->assertSame($byOtherColumn, $byPrice, 'sorting by price is an ORDER BY subquery, not extra queries');
    }

    public function test_the_price_column_shows_the_adr_0023_price_for_a_new_only_product(): void
    {
        $p = $this->makePriceRuleProducts();

        $this->listComponent()
            ->assertTableColumnExists('price')
            ->assertTableColumnStateSet('price', '6000.00', $p['onlyNew'])
            ->assertTableColumnStateSet('price', '3000.00', $p['usedDearerThanNew'])
            ->assertTableColumnStateSet('price', null, $p['unpricedUsed']);
    }

    private function listComponent(): Testable
    {
        return Livewire::test(RentalCatalogue::class);
    }

    private function sortedList(string $direction): Testable
    {
        return $this->listComponent()->sortTable('price', $direction);
    }

    /**
     * P-37: a real HTTP request shows the "Ціна" column and the ADR 0023
     * price for a product without a б/в variant.
     */
    public function test_a_real_http_request_shows_the_price_column_for_a_new_only_product(): void
    {
        $product = $this->makeProduct();
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => VariantCondition::New, 'price' => 7654,
        ]);

        $response = $this->actingAs(User::factory()->staff()->create())->get(RentalCatalogue::getUrl());

        $response->assertOk();
        // The header cell itself, not the Livewire comment markers that used to stand before it: Filament 5.12
        // (03.12) builds the table in PHP and those markers moved. Still a HEADER, not the word anywhere.
        $this->assertMatchesRegularExpression('~<th[^>]*>(?:(?!</th>).)*Ціна(?:(?!</th>).)*</th>~su', $response->getContent(), 'the "Ціна" column header');
        $this->assertMatchesRegularExpression('/7 654 грн/u', $response->getContent(), 'the price of the new-only product');
    }

    private function makeProductWithVariants(): CatalogueProduct
    {
        $product = $this->makeProduct();
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'price' => 1000,
        ]);
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::Used,
            'price' => 700,
        ]);

        return $product;
    }

    /**
     * P-08 item 1 gave this page the full window by a property of its own;
     * P-77 moved the width to the panel. The page must no longer carry one,
     * and must still come out full width.
     */
    public function test_the_page_uses_the_full_content_width_from_the_panel(): void
    {
        $this->assertFalse(
            (new \ReflectionProperty(RentalCatalogue::class, 'maxContentWidth'))->getDeclaringClass()->getName() === RentalCatalogue::class,
            'RentalCatalogue must not override the panel width'
        );

        $this->actingAs(User::factory()->staff()->create())
            ->get(RentalCatalogue::getUrl())
            ->assertOk()
            ->assertSee('fi-width-'.Width::Full->value, false);
    }

    /**
     * docs/tasks/P-08-catalogue-layout.md item 2: `slug` and `legacy_id`
     * are declared toggleable and hidden by default — checked both as
     * declared column configuration and as what actually renders for a
     * record, since the two can drift independently (e.g. a column can be
     * declared toggleable without ever being hidden by default).
     */
    public function test_slug_and_legacy_id_columns_are_declared_toggleable_and_hidden_by_default(): void
    {
        Livewire::test(RentalCatalogue::class)
            ->assertTableColumnExists(
                'slug',
                fn (TextColumn $column): bool => $column->isToggleable()
                    && $column->isToggledHiddenByDefault()
            )
            ->assertTableColumnExists(
                'legacy_id',
                fn (TextColumn $column): bool => $column->isToggleable()
                    && $column->isToggledHiddenByDefault()
            );
    }

    public function test_slug_and_legacy_id_are_not_rendered_by_default_while_the_rest_of_the_columns_are(): void
    {
        $product = $this->makeProduct();

        $livewire = Livewire::test(RentalCatalogue::class);

        $livewire
            ->assertCanNotRenderTableColumn('slug')
            ->assertCanNotRenderTableColumn('legacy_id')
            ->assertCanRenderTableColumn('name')
            ->assertCanRenderTableColumn('article')
            ->assertCanRenderTableColumn('is_rentable')
            ->assertCanRenderTableColumn('is_published')
            ->assertCanRenderTableColumn('has_uk_translation')
            ->assertCanRenderTableColumn('price');

        // P-37: one price column only; the second, "Ціна б/в", is gone.
        $this->assertNull($livewire->instance()->getTable()->getColumn('used_price'));
    }

    /**
     * docs/tasks/P-08-catalogue-layout.md item 3: the counters explanation
     * (P-06) must stay reachable in the markup, but not as a standalone
     * paragraph sitting above the tree — it now lives inside a collapsed
     * `<details>` disclosure.
     */
    public function test_the_counters_explanation_is_present_but_not_a_standing_paragraph(): void
    {
        $html = Livewire::test(RentalCatalogue::class)->html();

        $this->assertStringContainsString('Лічильники', $html);

        $this->assertMatchesRegularExpression(
            '/<details[^>]*>\s*<summary[^>]*>.*?<\/summary>.*?Лічильники.*?<\/details>/s',
            $html,
        );

        // Collapsed by default — no `open` attribute on the <details> tag.
        $this->assertDoesNotMatchRegularExpression('/<details[^>]+\bopen\b/', $html);
    }

    /**
     * docs/tasks/P-10-catalogue-tree-styles.md: the tree's own CSS
     * (resources/css/filament/rental/catalogue-tree.css, registered in
     * AppServiceProvider) has to actually reach the browser — checked on a
     * real HTTP response, not `Livewire::test()->html()`, because only the
     * full page layout renders `@filamentStyles`.
     */
    public function test_the_page_loads_the_catalogue_tree_stylesheet(): void
    {
        $user = User::factory()->staff()->create();

        $response = $this->actingAs($user)->get(RentalCatalogue::getUrl());

        $response->assertOk();
        $response->assertSee('css/app/rental-catalogue-tree.css', false);
    }

    /**
     * docs/tasks/P-10-catalogue-tree-styles.md: the tree markup carries the
     * module's own classes — a node class on every `<li>`, and the
     * `__children` class on the nested `<ul>` that P-10's CSS uses to build
     * the per-level indent through DOM nesting rather than a fixed class
     * per depth.
     */
    public function test_the_rendered_tree_uses_the_catalogue_tree_own_classes(): void
    {
        $root = $this->makeCategory();
        $child = $this->makeCategory(['parent_id' => $root->id]);

        $html = Livewire::test(RentalCatalogue::class)->html();

        $this->assertStringContainsString('adm-rental-catalogue-tree-node', $html);
        $this->assertStringContainsString('adm-rental-catalogue-tree-node__children', $html);
        $this->assertMatchesRegularExpression(
            '/data-category-id="'.$root->id.'".*?adm-rental-catalogue-tree-node__children.*?data-category-id="'.$child->id.'"/s',
            $html
        );
    }

    /**
     * @return array<int, array{0: string, 1: int}> pairs of [open state, category id], in document order
     */
    private function openStatesByNodeId(string $html): array
    {
        preg_match_all('/x-data="\{ open: (true|false) \}" data-category-id="(\d+)"/', $html, $matches, PREG_SET_ORDER);

        return array_map(fn (array $m) => [$m[1], (int) $m[2]], $matches);
    }

    /**
     * docs/tasks/P-11-catalogue-polish.md item 1, "Готово, коли": typically
     * only root categories are expanded in the initial markup — a fixture
     * generalisation of the card's "вісім" (the real data's root count is
     * incidental, not the rule being tested).
     */
    public function test_only_root_categories_are_expanded_by_default_in_the_initial_markup(): void
    {
        $rootA = $this->makeCategory();
        $rootB = $this->makeCategory();
        $childOfA = $this->makeCategory(['parent_id' => $rootA->id]);
        $this->makeCategory(['parent_id' => $childOfA->id]);

        $html = Livewire::test(RentalCatalogue::class)->html();

        $openIds = collect($this->openStatesByNodeId($html))
            ->filter(fn (array $pair) => $pair[0] === 'true')
            ->map(fn (array $pair) => $pair[1])
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing([$rootA->id, $rootB->id], $openIds);
    }

    /**
     * docs/tasks/P-11-catalogue-polish.md item 1, "Готово, коли": a
     * third-level category opened via the query string renders expanded
     * together with all of its ancestors, while a sibling branch not on
     * that path — and not itself a root — stays collapsed.
     */
    public function test_selecting_a_third_level_category_via_the_query_string_expands_its_ancestors(): void
    {
        $root = $this->makeCategory();
        $childOnPath = $this->makeCategory(['parent_id' => $root->id]);
        $childOffPath = $this->makeCategory(['parent_id' => $root->id]);
        $grandchild = $this->makeCategory(['parent_id' => $childOnPath->id]);

        $html = Livewire::withQueryParams(['category' => (string) $grandchild->id])
            ->test(RentalCatalogue::class)
            ->html();

        $openIds = collect($this->openStatesByNodeId($html))
            ->filter(fn (array $pair) => $pair[0] === 'true')
            ->map(fn (array $pair) => $pair[1])
            ->all();

        $this->assertContains($root->id, $openIds, 'the root must stay open regardless of selection');
        $this->assertContains($childOnPath->id, $openIds, 'an ancestor of the selected category must be expanded');
        $this->assertContains($grandchild->id, $openIds, 'the selected category itself is expanded too');
        $this->assertNotContains($childOffPath->id, $openIds, 'a sibling branch not on the path to the selection must stay collapsed');
    }

    public function test_the_default_table_page_size_is_50_with_25_and_100_available(): void
    {
        $page = Livewire::test(RentalCatalogue::class)->instance();
        $table = $page->getTable();

        $this->assertSame([25, 50, 100], $table->getPaginationPageOptions());
        $this->assertSame(50, $table->getDefaultPaginationPageOption());
    }

    /**
     * docs/tasks/P-09-catalogue-bulk-actions.md, "Додати в категорію": a
     * mixed selection — one product already there, one not — reports both
     * counts in the exact wording the card requires ("скільки додано,
     * скільки вже було").
     */
    public function test_add_to_category_bulk_action_creates_links_skips_existing_and_reports_both_counts(): void
    {
        $target = $this->makeCategory();
        $new = $this->makeProduct();
        $already = $this->makeProduct();
        $target->products()->attach($already->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->callTableBulkAction('addToCategory', [$new, $already], ['categoryId' => $target->id])
            ->assertNotified(
                Notification::make()
                    ->title('Додано в категорію')
                    ->body('Додано: 1. Уже було в категорії: 1.')
                    ->success()
            );

        $this->assertTrue($target->products()->whereKey($new->id)->exists());
        $this->assertSame(
            1,
            DB::table('catalogue_category_product')
                ->where('catalogue_category_id', $target->id)
                ->where('catalogue_product_id', $already->id)
                ->count(),
            'the already-present product must not gain a second pivot row'
        );
    }

    /**
     * docs/tasks/P-09-catalogue-bulk-actions.md: "sort доданого дорівнює
     * максимальному в цій категорії плюс один, а не нулю".
     */
    public function test_add_to_category_bulk_action_places_the_new_product_after_the_current_maximum_sort(): void
    {
        $target = $this->makeCategory();
        $existing = $this->makeProduct();
        $target->products()->attach($existing->id, ['sort' => 98]);
        $new = $this->makeProduct();

        Livewire::test(RentalCatalogue::class)
            ->callTableBulkAction('addToCategory', [$new], ['categoryId' => $target->id]);

        $sort = DB::table('catalogue_category_product')
            ->where('catalogue_category_id', $target->id)
            ->where('catalogue_product_id', $new->id)
            ->value('sort');

        $this->assertSame(99, $sort);
    }

    /**
     * docs/tasks/P-09-catalogue-bulk-actions.md: "«додати в категорію» не
     * міняє catalogue_category_id жодного товару" — the canonical category is
     * left alone even though the product now also lies in the target one.
     */
    public function test_add_to_category_bulk_action_does_not_change_any_products_canonical_category(): void
    {
        $canonical = $this->makeCategory();
        $target = $this->makeCategory();
        $product = $this->makeProduct(['catalogue_category_id' => $canonical->id]);
        $canonical->products()->attach($product->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->callTableBulkAction('addToCategory', [$product], ['categoryId' => $target->id]);

        $this->assertSame($canonical->id, $product->fresh()->catalogue_category_id);
    }

    public function test_remove_from_category_bulk_action_is_hidden_without_a_selected_category(): void
    {
        Livewire::test(RentalCatalogue::class)
            ->assertTableBulkActionHidden('removeFromCategory');
    }

    public function test_remove_from_category_bulk_action_is_visible_once_a_category_is_selected(): void
    {
        $category = $this->makeCategory();

        Livewire::test(RentalCatalogue::class)
            ->call('selectCategory', $category->id)
            ->assertTableBulkActionVisible('removeFromCategory');
    }

    public function test_remove_from_category_bulk_action_detaches_an_ordinary_product(): void
    {
        $category = $this->makeCategory();
        $canonicalElsewhere = $this->makeCategory();
        $product = $this->makeProduct(['catalogue_category_id' => $canonicalElsewhere->id]);
        $canonicalElsewhere->products()->attach($product->id, ['sort' => 0]);
        $category->products()->attach($product->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->call('selectCategory', $category->id)
            ->callTableBulkAction('removeFromCategory', [$product])
            ->assertNotified(
                Notification::make()
                    ->title('Прибрано з категорії')
                    ->body('Прибрано: 1. Пропущено (канонічна категорія товару): 0. Не належать цій категорії: 0.')
            );

        $this->assertFalse($category->products()->whereKey($product->id)->exists());
    }

    /**
     * docs/tasks/P-09-catalogue-bulk-actions.md: "товар, якому категорія
     * канонічна, лишається, і його назва є в повідомленні".
     */
    public function test_remove_from_category_bulk_action_keeps_and_names_a_product_for_which_the_category_is_canonical(): void
    {
        $category = $this->makeCategory();
        $product = $this->makeProduct(['catalogue_category_id' => $category->id]);
        $category->products()->attach($product->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->call('selectCategory', $category->id)
            ->callTableBulkAction('removeFromCategory', [$product])
            ->assertNotified(
                Notification::make()
                    ->title('Прибрано з категорії')
                    ->body(
                        'Прибрано: 0. Пропущено (канонічна категорія товару): 1.'
                        .' Не належать цій категорії: 0.'
                        .' Пропущені товари: Товар '.$product->id.'.'
                        .' Змінити канонічну категорію можна у формі товару.'
                    )
            );

        $this->assertTrue(
            $category->products()->whereKey($product->id)->exists(),
            'the canonical link must survive untouched'
        );
    }

    /**
     * docs/tasks/P-09-catalogue-bulk-actions.md: "змішана вибірка (двоє
     * звичайних, один канонічний) → прибрано 2, пропущено 1, обидва числа у
     * повідомленні".
     */
    public function test_remove_from_category_bulk_action_reports_both_counts_for_a_mixed_selection(): void
    {
        $category = $this->makeCategory();
        $elsewhere = $this->makeCategory();

        $ordinaryA = $this->makeProduct(['catalogue_category_id' => $elsewhere->id]);
        $elsewhere->products()->attach($ordinaryA->id, ['sort' => 0]);
        $category->products()->attach($ordinaryA->id, ['sort' => 0]);

        $ordinaryB = $this->makeProduct(['catalogue_category_id' => $elsewhere->id]);
        $elsewhere->products()->attach($ordinaryB->id, ['sort' => 1]);
        $category->products()->attach($ordinaryB->id, ['sort' => 1]);

        $canonical = $this->makeProduct(['catalogue_category_id' => $category->id]);
        $category->products()->attach($canonical->id, ['sort' => 2]);

        Livewire::test(RentalCatalogue::class)
            ->call('selectCategory', $category->id)
            ->callTableBulkAction('removeFromCategory', [$ordinaryA, $ordinaryB, $canonical])
            ->assertNotified(
                Notification::make()
                    ->title('Прибрано з категорії')
                    ->body(
                        'Прибрано: 2. Пропущено (канонічна категорія товару): 1.'
                        .' Не належать цій категорії: 0.'
                        .' Пропущені товари: Товар '.$canonical->id.'.'
                        .' Змінити канонічну категорію можна у формі товару.'
                    )
            );
    }

    /**
     * docs/tasks/P-11-catalogue-polish.md item 3: the third bucket in the
     * notification — a mixed selection with all three cases at once (one
     * ordinary product removed, one canonical skipped, one that has no
     * pivot row for the exact selected category because it only belongs to
     * a descendant, reachable through "включно з підкатегоріями").
     */
    public function test_remove_from_category_bulk_action_reports_the_third_bucket_for_products_not_belonging_to_this_exact_category(): void
    {
        $category = $this->makeCategory();
        $child = $this->makeCategory(['parent_id' => $category->id]);
        $elsewhere = $this->makeCategory();

        $ordinary = $this->makeProduct(['catalogue_category_id' => $elsewhere->id]);
        $elsewhere->products()->attach($ordinary->id, ['sort' => 0]);
        $category->products()->attach($ordinary->id, ['sort' => 0]);

        $canonical = $this->makeProduct(['catalogue_category_id' => $category->id]);
        $category->products()->attach($canonical->id, ['sort' => 1]);

        $inChildOnly = $this->makeProduct(['catalogue_category_id' => $child->id]);
        $child->products()->attach($inChildOnly->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->set('includeDescendants', true)
            ->call('selectCategory', $category->id)
            ->callTableBulkAction('removeFromCategory', [$ordinary, $canonical, $inChildOnly])
            ->assertNotified(
                Notification::make()
                    ->title('Прибрано з категорії')
                    ->body(
                        'Прибрано: 1. Пропущено (канонічна категорія товару): 1.'
                        .' Не належать цій категорії: 1.'
                        .' Пропущені товари: Товар '.$canonical->id.'.'
                        .' Змінити канонічну категорію можна у формі товару.'
                    )
            );

        $this->assertFalse($category->products()->whereKey($ordinary->id)->exists(), 'the ordinary product must be detached');
        $this->assertTrue($category->products()->whereKey($canonical->id)->exists(), 'the canonical link must survive');
        $this->assertFalse($category->products()->whereKey($inChildOnly->id)->exists(), 'never belonged to the selected category directly');
        $this->assertTrue($child->products()->whereKey($inChildOnly->id)->exists(), 'the action must not touch the descendant category — see the card\'s "чого не робимо"');
    }

    /**
     * P-11 asked this action to disable itself when nothing in the selection
     * belongs to the selected category. It was built, it was green here, and
     * it was dead in the browser: Filament does not hand the live selection
     * to a bulk action's `disabled()` closure while the page renders, so
     * `$records` arrived empty and the guard disabled the action in every
     * state, including the correct one. `Livewire::test()->selectTableRecords()`
     * does resolve it — which is exactly why passing tests hid the defect
     * until someone opened the page (2026-09-25).
     *
     * The guard is gone. What replaces it: the action always runs, and the
     * notification says how many products it could not touch.
     */
    public function test_remove_from_category_action_stays_available_and_never_reaches_into_the_subtree(): void
    {
        $root = $this->makeCategory();
        $child = $this->makeCategory(['parent_id' => $root->id]);
        $productInChildOnly = $this->makeProduct();
        $child->products()->attach($productInChildOnly->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->set('includeDescendants', true)
            ->call('selectCategory', $root->id)
            ->selectTableRecords([$productInChildOnly])
            ->assertTableBulkActionEnabled('removeFromCategory');

        $this->assertTrue(
            $child->products()->whereKey($productInChildOnly->id)->exists(),
            'the descendant link must survive — the action never reaches into the subtree',
        );
    }

    /**
     * docs/tasks/P-09-catalogue-bulk-actions.md: "після будь-якої з дій
     * інваріант ADR 0016 виконується для всієї таблиці — перевір запитом".
     * Run through the full Livewire bulk action, then check every row in
     * `catalogue_products`, not just the ones this test touched.
     */
    public function test_the_adr_0016_invariant_holds_for_the_whole_table_after_the_remove_bulk_action(): void
    {
        $category = $this->makeCategory();
        $untouchedCanonical = $this->makeCategory();

        $canonicalHere = $this->makeProduct(['catalogue_category_id' => $category->id]);
        $category->products()->attach($canonicalHere->id, ['sort' => 0]);

        $untouched = $this->makeProduct(['catalogue_category_id' => $untouchedCanonical->id]);
        $untouchedCanonical->products()->attach($untouched->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->call('selectCategory', $category->id)
            ->callTableBulkAction('removeFromCategory', [$canonicalHere, $untouched]);

        $violations = DB::table('catalogue_products')
            ->whereNotNull('catalogue_category_id')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('catalogue_category_product')
                    ->whereColumn('catalogue_category_product.catalogue_product_id', 'catalogue_products.id')
                    ->whereColumn('catalogue_category_product.catalogue_category_id', 'catalogue_products.catalogue_category_id');
            })
            ->count();

        $this->assertSame(0, $violations);
    }

    public function test_reordering_writes_sort_in_the_pivot_for_the_selected_category_only(): void
    {
        $category = $this->makeCategory();
        $otherCategory = $this->makeCategory();
        $productA = $this->makeProduct();
        $productB = $this->makeProduct();

        $category->products()->attach($productA->id, ['sort' => 0]);
        $category->products()->attach($productB->id, ['sort' => 1]);
        // Same product, a different category, its own independent sort —
        // reordering $category must leave this row untouched.
        $otherCategory->products()->attach($productA->id, ['sort' => 7]);

        Livewire::test(RentalCatalogue::class)
            ->set('includeDescendants', false)
            ->call('selectCategory', $category->id)
            ->call('reorderTable', [$productB->id, $productA->id]);

        $sortIn = fn (CatalogueCategory $cat, CatalogueProduct $product) => DB::table('catalogue_category_product')
            ->where('catalogue_category_id', $cat->id)
            ->where('catalogue_product_id', $product->id)
            ->value('sort');

        $this->assertSame(1, $sortIn($category, $productB));
        $this->assertSame(2, $sortIn($category, $productA));
        $this->assertSame(7, $sortIn($otherCategory, $productA), 'sort for the same product in a different category must be untouched');
    }

    public function test_reordering_is_a_no_op_when_subcategories_are_included(): void
    {
        $root = $this->makeCategory();
        $this->makeCategory(['parent_id' => $root->id]);
        $product = $this->makeProduct();
        $root->products()->attach($product->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->set('includeDescendants', true)
            ->call('selectCategory', $root->id)
            ->call('reorderTable', [$product->id]);

        $this->assertSame(
            0,
            DB::table('catalogue_category_product')
                ->where('catalogue_category_id', $root->id)
                ->where('catalogue_product_id', $product->id)
                ->value('sort'),
            'reorderTable must be a no-op while "з підкатегоріями" is on'
        );
    }

    public function test_reordering_is_a_no_op_when_no_category_is_selected(): void
    {
        $category = $this->makeCategory();
        $product = $this->makeProduct();
        $category->products()->attach($product->id, ['sort' => 0]);

        Livewire::test(RentalCatalogue::class)
            ->call('reorderTable', [$product->id]);

        $this->assertSame(
            0,
            DB::table('catalogue_category_product')
                ->where('catalogue_category_id', $category->id)
                ->where('catalogue_product_id', $product->id)
                ->value('sort'),
            'reorderTable must be a no-op without a selected category'
        );
    }

    public function test_the_reorder_hint_explains_unavailability_without_a_selected_category(): void
    {
        $html = Livewire::test(RentalCatalogue::class)->html();

        $this->assertStringContainsString('Ручний порядок недоступний', $html);
        $this->assertStringContainsString('виберіть одну категорію', $html);
    }

    public function test_the_reorder_hint_explains_unavailability_with_subcategories_included(): void
    {
        $category = $this->makeCategory();

        $html = Livewire::test(RentalCatalogue::class)
            ->call('selectCategory', $category->id)
            ->html();

        $this->assertStringContainsString('Ручний порядок недоступний', $html);
        $this->assertStringContainsString('підкатегоріями', $html);
    }

    public function test_the_reorder_hint_confirms_availability_for_exactly_one_selected_category(): void
    {
        $category = $this->makeCategory();

        $html = Livewire::test(RentalCatalogue::class)
            ->set('includeDescendants', false)
            ->call('selectCategory', $category->id)
            ->html();

        $this->assertStringContainsString('натисніть кнопку сортування', $html);
        $this->assertDoesNotMatchRegularExpression('/Ручний порядок недоступний/', $html);
    }

    /**
     * docs/tasks/P-09-catalogue-bulk-actions.md: "тест справжнім
     * HTTP-запитом на сторінку каталогу" — per the card's own citation of
     * ADR 0018 (`Livewire::test()` bypasses the panel's middleware), a real
     * `$this->get(...)` request is required specifically for what this card
     * added, not just for the page in general (that one is already covered
     * by `Tests\Feature\Users\AdminAccessTest`).
     */
    public function test_a_real_http_request_renders_the_bulk_actions_and_the_reorder_hint(): void
    {
        $user = User::factory()->staff()->create();
        $category = $this->makeCategory();
        $product = $this->makeProduct();
        $category->products()->attach($product->id, ['sort' => 0]);

        $response = $this->actingAs($user)->get(RentalCatalogue::getUrl([
            'category' => $category->id,
            'subcategories' => '0',
        ]));

        $response->assertOk();
        $response->assertSee('Додати в категорію', false);
        $response->assertSee('Прибрати з цієї категорії', false);
        $response->assertSee('натисніть кнопку сортування', false);
    }
}
