<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\ProductCondition;
use App\Modules\Rental\Models\RentalCategory;
use App\Modules\Rental\Models\RentalProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Behaviour coverage for `rental_category_product` (P-05, ADR 0016). No
 * data is populated here — that is E-03 — only the shape and the
 * behaviour of the two new relations plus the canonical-category
 * invariant.
 */
class CategoryPivotTest extends TestCase
{
    use RefreshDatabase;

    private function makeCategory(): RentalCategory
    {
        static $n = 0;
        $n++;

        return RentalCategory::create([
            'sort' => $n,
            'is_active' => true,
        ]);
    }

    private function makeProduct(?int $categoryId = null): RentalProduct
    {
        static $n = 0;
        $n++;

        return RentalProduct::create([
            'rental_category_id' => $categoryId,
            'slug' => "product-{$n}",
            'article' => "ART-{$n}",
            'status' => 'enabled',
            'condition' => ProductCondition::New,
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);
    }

    public function test_product_categories_are_read_in_sort_order(): void
    {
        $product = $this->makeProduct();
        $a = $this->makeCategory();
        $b = $this->makeCategory();
        $c = $this->makeCategory();

        $product->categories()->attach([
            $a->id => ['sort' => 2],
            $b->id => ['sort' => 0],
            $c->id => ['sort' => 1],
        ]);

        $this->assertSame(
            [$b->id, $c->id, $a->id],
            $product->categories()->get()->pluck('id')->all()
        );
    }

    public function test_changing_sort_changes_the_read_order(): void
    {
        $product = $this->makeProduct();
        $a = $this->makeCategory();
        $b = $this->makeCategory();

        $product->categories()->attach([
            $a->id => ['sort' => 0],
            $b->id => ['sort' => 1],
        ]);

        $this->assertSame([$a->id, $b->id], $product->categories()->get()->pluck('id')->all());

        $product->categories()->updateExistingPivot($a->id, ['sort' => 5]);

        $this->assertSame([$b->id, $a->id], $product->fresh()->categories()->get()->pluck('id')->all());
    }

    public function test_category_products_are_read_in_sort_order_too(): void
    {
        $category = $this->makeCategory();
        $p1 = $this->makeProduct();
        $p2 = $this->makeProduct();

        $category->products()->attach([
            $p1->id => ['sort' => 3],
            $p2->id => ['sort' => 1],
        ]);

        $this->assertSame([$p2->id, $p1->id], $category->products()->get()->pluck('id')->all());
    }

    /**
     * The behavioural test above can pass by accident: the
     * `(rental_category_id, sort)` index on the pivot happens to make MySQL
     * return already-sorted rows even without an explicit `ORDER BY`
     * (confirmed while deliberately breaking this test for the P-05 report).
     * This asserts the ordering is actually declared in the query, not
     * relying on an optimizer side effect that SQL never promises.
     */
    public function test_both_relations_declare_explicit_sort_ordering(): void
    {
        $product = $this->makeProduct();
        $category = $this->makeCategory();

        $this->assertNotEmpty(
            $product->categories()->toBase()->orders,
            'RentalProduct::categories() must declare an explicit sort order'
        );
        $this->assertNotEmpty(
            $category->products()->toBase()->orders,
            'RentalCategory::products() must declare an explicit sort order'
        );
    }

    public function test_the_same_product_category_pair_cannot_be_attached_twice(): void
    {
        $product = $this->makeProduct();
        $category = $this->makeCategory();

        $product->categories()->attach($category->id, ['sort' => 0]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        $product->categories()->attach($category->id, ['sort' => 1]);
    }

    public function test_canonical_category_outside_the_links_is_rejected(): void
    {
        $product = $this->makeProduct();
        $inLinks = $this->makeCategory();
        $outsideLinks = $this->makeCategory();

        $product->categories()->attach($inLinks->id, ['sort' => 0]);

        $this->expectException(RuntimeException::class);

        $product->update(['rental_category_id' => $outsideLinks->id]);
    }

    public function test_canonical_category_among_the_links_is_accepted(): void
    {
        $product = $this->makeProduct();
        $category = $this->makeCategory();

        $product->categories()->attach($category->id, ['sort' => 0]);
        $product->update(['rental_category_id' => $category->id]);

        $this->assertSame($category->id, $product->fresh()->rental_category_id);
    }

    public function test_null_canonical_category_is_allowed_even_with_links(): void
    {
        $product = $this->makeProduct();
        $category = $this->makeCategory();

        $product->categories()->attach($category->id, ['sort' => 0]);
        $product->update(['rental_category_id' => null]);

        $this->assertNull($product->fresh()->rental_category_id);
    }

    public function test_deleting_a_category_removes_its_links_but_not_the_product(): void
    {
        $product = $this->makeProduct();
        $category = $this->makeCategory();

        $product->categories()->attach($category->id, ['sort' => 0]);
        $this->assertDatabaseCount('rental_category_product', 1);

        $category->delete();

        $this->assertDatabaseCount('rental_category_product', 0);
        $this->assertDatabaseHas('rental_products', ['id' => $product->id]);
    }
}
