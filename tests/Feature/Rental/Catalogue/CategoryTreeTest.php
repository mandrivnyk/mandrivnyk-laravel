<?php

namespace Tests\Feature\Rental\Catalogue;

use App\Modules\Rental\Catalogue\CategoryTree;
use App\Modules\Rental\Enums\ProductCondition;
use App\Modules\Rental\Models\RentalCategory;
use App\Modules\Rental\Models\RentalCategoryTranslation;
use App\Modules\Rental\Models\RentalProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-06-rental-catalogue-page.md, "Два лічильники" and "Запити".
 * Fixtures only — the live 75-category tree is exercised by hand
 * (see the port report), not by this suite.
 */
class CategoryTreeTest extends TestCase
{
    use RefreshDatabase;

    private static int $sequence = 0;

    private function makeCategory(array $overrides = []): RentalCategory
    {
        self::$sequence++;

        $category = RentalCategory::create(array_merge([
            'sort' => self::$sequence,
            'is_active' => true,
        ], $overrides));

        RentalCategoryTranslation::create([
            'rental_category_id' => $category->id,
            'locale' => 'ru',
            'name' => "Категория {$category->id}",
        ]);

        return $category;
    }

    private function makeProduct(): RentalProduct
    {
        self::$sequence++;

        return RentalProduct::create([
            'slug' => 'product-'.self::$sequence,
            'status' => 'enabled',
            'condition' => ProductCondition::New,
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);
    }

    public function test_own_count_is_the_number_of_pivot_rows_for_that_exact_category(): void
    {
        $root = $this->makeCategory();
        $child = $this->makeCategory(['parent_id' => $root->id]);

        $productInRoot = $this->makeProduct();
        $productInChild = $this->makeProduct();

        $root->products()->attach($productInRoot->id, ['sort' => 0]);
        $child->products()->attach($productInChild->id, ['sort' => 0]);

        $roots = CategoryTree::build();
        $rootNode = CategoryTree::find($roots, $root->id);

        $this->assertSame(1, $rootNode->ownCount, 'own count must not include the child\'s product');
    }

    public function test_subtree_count_deduplicates_a_product_shared_by_two_subcategories(): void
    {
        $root = $this->makeCategory();
        $childA = $this->makeCategory(['parent_id' => $root->id]);
        $childB = $this->makeCategory(['parent_id' => $root->id]);

        $sharedProduct = $this->makeProduct();

        $childA->products()->attach($sharedProduct->id, ['sort' => 0]);
        $childB->products()->attach($sharedProduct->id, ['sort' => 0]);

        $roots = CategoryTree::build();
        $rootNode = CategoryTree::find($roots, $root->id);

        $this->assertSame(0, $rootNode->ownCount);
        $this->assertSame(
            1,
            $rootNode->subtreeCount,
            'a product lying in both subcategories must be counted once, not twice — ADR 0016'
        );
    }

    public function test_subtree_count_without_sharing_sums_normally(): void
    {
        $root = $this->makeCategory();
        $childA = $this->makeCategory(['parent_id' => $root->id]);
        $childB = $this->makeCategory(['parent_id' => $root->id]);

        $productA = $this->makeProduct();
        $productB = $this->makeProduct();

        $childA->products()->attach($productA->id, ['sort' => 0]);
        $childB->products()->attach($productB->id, ['sort' => 0]);

        $roots = CategoryTree::build();
        $rootNode = CategoryTree::find($roots, $root->id);

        $this->assertSame(2, $rootNode->subtreeCount);
    }

    /**
     * docs/tasks/P-11-catalogue-polish.md item 1: `CategoryTree::pathIds()`
     * is what `RentalCatalogue::expandedCategoryIds()` uses to expand a
     * selected category's ancestors — pinned down here on its own, without
     * the Livewire page around it.
     */
    public function test_path_ids_returns_root_through_the_target_category_inclusive(): void
    {
        $root = $this->makeCategory();
        $child = $this->makeCategory(['parent_id' => $root->id]);
        $grandchild = $this->makeCategory(['parent_id' => $child->id]);
        $this->makeCategory(['parent_id' => $root->id]); // sibling of $child, not on the path

        $roots = CategoryTree::build();

        $this->assertSame(
            [$root->id, $child->id, $grandchild->id],
            CategoryTree::pathIds($roots, $grandchild->id)
        );
    }

    public function test_path_ids_is_empty_for_a_category_id_not_in_the_tree(): void
    {
        $root = $this->makeCategory();

        $roots = CategoryTree::build();

        $this->assertSame([], CategoryTree::pathIds($roots, $root->id + 1_000_000));
    }

    public function test_tree_query_count_does_not_depend_on_the_number_of_categories(): void
    {
        $this->makeCategory();
        $this->makeCategory();
        $this->makeCategory();

        $smallCount = $this->countQueriesFor(fn () => CategoryTree::build());

        // Grown to 30 categories total, not reset: the point is that adding
        // rows must not add queries, not that a fresh DB is required.
        for ($i = 0; $i < 27; $i++) {
            $this->makeCategory();
        }

        $largeCount = $this->countQueriesFor(fn () => CategoryTree::build());

        $this->assertGreaterThan(0, $smallCount);
        $this->assertSame(
            $smallCount,
            $largeCount,
            'CategoryTree::build() must issue the same number of queries regardless of category count'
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
}
