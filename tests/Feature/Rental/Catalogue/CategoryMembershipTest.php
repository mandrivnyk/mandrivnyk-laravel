<?php

namespace Tests\Feature\Rental\Catalogue;

use App\Modules\Rental\Catalogue\CategoryMembership;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-09-catalogue-bulk-actions.md: the two mass actions' logic,
 * exercised directly against the service — `RentalCataloguePageTest` covers
 * the Livewire wiring around it (notification text, bulk action visibility).
 */
class CategoryMembershipTest extends TestCase
{
    use RefreshDatabase;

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

        return CatalogueProduct::create(array_merge([
            'slug' => "product-{$this->currentSequence()}",
            'is_rentable' => true,
            'max_quantity' => 1,
            'servicing_days' => 1,
        ], $overrides));
    }

    private function currentSequence(): int
    {
        return self::$sequence;
    }

    public function test_add_creates_a_pivot_row_for_a_product_not_yet_in_the_category(): void
    {
        $category = $this->makeCategory();
        $product = $this->makeProduct();

        $result = CategoryMembership::add($category, [$product->id]);

        $this->assertSame(1, $result->added);
        $this->assertSame(0, $result->alreadyPresent);
        $this->assertTrue($category->products()->whereKey($product->id)->exists());
    }

    public function test_add_skips_a_product_already_in_the_category_without_erroring_or_duplicating(): void
    {
        $category = $this->makeCategory();
        $product = $this->makeProduct();
        $category->products()->attach($product->id, ['sort' => 5]);

        $result = CategoryMembership::add($category, [$product->id]);

        $this->assertSame(0, $result->added);
        $this->assertSame(1, $result->alreadyPresent);
        $this->assertSame(
            1,
            DB::table('catalogue_category_product')
                ->where('catalogue_category_id', $category->id)
                ->where('catalogue_product_id', $product->id)
                ->count(),
            'attaching an already-present product must not create a second row'
        );
    }

    public function test_add_sets_sort_to_one_past_the_categorys_current_maximum(): void
    {
        $category = $this->makeCategory();
        $already = $this->makeProduct();
        $category->products()->attach($already->id, ['sort' => 98]);

        $new = $this->makeProduct();
        CategoryMembership::add($category, [$new->id]);

        $sort = DB::table('catalogue_category_product')
            ->where('catalogue_category_id', $category->id)
            ->where('catalogue_product_id', $new->id)
            ->value('sort');

        $this->assertSame(99, $sort);
    }

    public function test_add_to_an_empty_category_does_not_start_at_a_negative_sort(): void
    {
        $category = $this->makeCategory();
        $product = $this->makeProduct();

        CategoryMembership::add($category, [$product->id]);

        $sort = DB::table('catalogue_category_product')
            ->where('catalogue_category_id', $category->id)
            ->where('catalogue_product_id', $product->id)
            ->value('sort');

        $this->assertSame(0, $sort);
    }

    public function test_add_does_not_change_any_products_canonical_category(): void
    {
        $canonical = $this->makeCategory();
        $target = $this->makeCategory();
        $product = $this->makeProduct(['catalogue_category_id' => $canonical->id]);
        $canonical->products()->attach($product->id, ['sort' => 0]);

        CategoryMembership::add($target, [$product->id]);

        $this->assertSame($canonical->id, $product->fresh()->catalogue_category_id);
    }

    public function test_remove_detaches_a_product_whose_canonical_category_is_elsewhere(): void
    {
        $canonical = $this->makeCategory();
        $category = $this->makeCategory();
        $product = $this->makeProduct(['catalogue_category_id' => $canonical->id]);
        $canonical->products()->attach($product->id, ['sort' => 0]);
        $category->products()->attach($product->id, ['sort' => 0]);

        $result = CategoryMembership::remove($category, [$product]);

        $this->assertSame(1, $result->removed);
        $this->assertSame([], $result->skipped);
        $this->assertFalse($category->products()->whereKey($product->id)->exists());
    }

    public function test_remove_skips_a_product_for_which_this_category_is_canonical(): void
    {
        $category = $this->makeCategory();
        $product = $this->makeProduct(['catalogue_category_id' => $category->id]);
        $category->products()->attach($product->id, ['sort' => 0]);

        $result = CategoryMembership::remove($category, [$product]);

        $this->assertSame(0, $result->removed);
        $this->assertCount(1, $result->skipped);
        $this->assertSame($product->id, $result->skipped[0]->id);
        $this->assertTrue(
            $category->products()->whereKey($product->id)->exists(),
            'the pivot row for the canonical category must survive untouched'
        );
    }

    /**
     * docs/tasks/P-11-catalogue-polish.md item 3: a product with no pivot
     * row for this category at all — `detach()` affects zero rows — is
     * counted in the third bucket, not silently ignored.
     */
    public function test_remove_reports_a_product_with_no_pivot_row_for_this_category_as_not_belonging(): void
    {
        $category = $this->makeCategory();
        $elsewhere = $this->makeCategory();
        $product = $this->makeProduct(['catalogue_category_id' => $elsewhere->id]);
        $elsewhere->products()->attach($product->id, ['sort' => 0]);
        // Deliberately not attached to $category.

        $result = CategoryMembership::remove($category, [$product]);

        $this->assertSame(0, $result->removed);
        $this->assertSame([], $result->skipped);
        $this->assertSame(0, $result->skippedCount());
        $this->assertCount(1, $result->notBelonging);
        $this->assertSame(1, $result->notBelongingCount());
        $this->assertSame($product->id, $result->notBelonging[0]->id);
    }

    public function test_remove_mixed_selection_reports_both_counts(): void
    {
        $category = $this->makeCategory();
        $canonicalElsewhere = $this->makeCategory();

        $ordinaryA = $this->makeProduct(['catalogue_category_id' => $canonicalElsewhere->id]);
        $canonicalElsewhere->products()->attach($ordinaryA->id, ['sort' => 0]);
        $category->products()->attach($ordinaryA->id, ['sort' => 0]);

        $ordinaryB = $this->makeProduct(['catalogue_category_id' => $canonicalElsewhere->id]);
        $canonicalElsewhere->products()->attach($ordinaryB->id, ['sort' => 1]);
        $category->products()->attach($ordinaryB->id, ['sort' => 1]);

        $canonicalHere = $this->makeProduct(['catalogue_category_id' => $category->id]);
        $category->products()->attach($canonicalHere->id, ['sort' => 2]);

        $result = CategoryMembership::remove($category, [$ordinaryA, $ordinaryB, $canonicalHere]);

        $this->assertSame(2, $result->removed);
        $this->assertCount(1, $result->skipped);
        $this->assertSame($canonicalHere->id, $result->skipped[0]->id);
    }

    /**
     * docs/tasks/P-09-catalogue-bulk-actions.md: "після будь-якої з дій
     * інваріант ADR 0016 виконується для всієї таблиці — перевір запитом, а
     * не для змінених рядків". `detach()` never fires `CatalogueProduct`'s own
     * `saving` guard (it is a pivot-only operation) — this is the query the
     * card asks for, run across every row, not just the ones this test
     * happened to touch.
     */
    public function test_the_adr_0016_invariant_holds_for_the_whole_table_after_add_and_remove(): void
    {
        $categoryA = $this->makeCategory();
        $categoryB = $this->makeCategory();

        $canonicalA = $this->makeProduct(['catalogue_category_id' => $categoryA->id]);
        $categoryA->products()->attach($canonicalA->id, ['sort' => 0]);

        $movable = $this->makeProduct(['catalogue_category_id' => $categoryB->id]);
        $categoryB->products()->attach($movable->id, ['sort' => 0]);
        $categoryA->products()->attach($movable->id, ['sort' => 1]);

        // Attempt to remove both from categoryA: the canonical one must be
        // skipped, the movable one detached.
        CategoryMembership::remove($categoryA, [$canonicalA, $movable]);

        // Also exercise add(), the direction that can never break the
        // invariant, to prove it truly holds for the whole table, not just
        // the rows remove() touched.
        CategoryMembership::add($categoryB, [$canonicalA->id]);

        $violations = DB::table('catalogue_products')
            ->whereNotNull('catalogue_category_id')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('catalogue_category_product')
                    ->whereColumn('catalogue_category_product.catalogue_product_id', 'catalogue_products.id')
                    ->whereColumn('catalogue_category_product.catalogue_category_id', 'catalogue_products.catalogue_category_id');
            })
            ->count();

        $this->assertSame(0, $violations, 'every product with a canonical category must still have a matching pivot row');
    }
}
