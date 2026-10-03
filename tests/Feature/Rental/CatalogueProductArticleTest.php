<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-76-article-follows-price.md (despite the file name, the
 * owner's answer of 2026-10-02 is the opposite): a product's article is its
 * main variant's — `main_variant_id` from legacy, else the first variant by
 * `sort`, id — and the price still follows ADR 0023. The two read different
 * variants on purpose.
 */
class CatalogueProductArticleTest extends TestCase
{
    use RefreshDatabase;

    private function product(): CatalogueProduct
    {
        static $n = 0;
        $n++;

        return CatalogueProduct::create(['slug' => "article-product-{$n}", 'is_rentable' => true, 'max_quantity' => 1, 'servicing_days' => 1]);
    }

    private function variant(CatalogueProduct $p, VariantCondition $c, array $o = []): CatalogueProductVariant
    {
        return CatalogueProductVariant::create(array_merge(['catalogue_product_id' => $p->id, 'condition' => $c], $o));
    }

    private function fresh(CatalogueProduct $p): CatalogueProduct
    {
        return $p->fresh()->load('variants');
    }

    public function test_article_is_the_main_variants_and_price_is_still_the_used_ones(): void
    {
        $p = $this->product();
        $new = $this->variant($p, VariantCondition::New, ['article' => 'NEW-A', 'price' => 5000, 'sort' => 1]);
        $this->variant($p, VariantCondition::Used, ['article' => 'USED-A', 'price' => 3000, 'sort' => 2]);
        $p->update(['main_variant_id' => $new->id]);

        $f = $this->fresh($p);
        $this->assertSame('NEW-A', $f->article);
        $this->assertSame('3000.00', $f->price, 'ADR 0023 untouched: price still comes from the б/в variant');
    }

    public function test_a_main_variant_without_an_article_shows_empty_not_another_variants_article(): void
    {
        $p = $this->product();
        $main = $this->variant($p, VariantCondition::New, ['article' => null, 'sort' => 1]);
        $this->variant($p, VariantCondition::Used, ['article' => 'USED-A', 'sort' => 2]);
        $p->update(['main_variant_id' => $main->id]);

        $this->assertNull($this->fresh($p)->article);
    }

    public function test_without_main_variant_id_the_first_variant_by_sort_then_id_answers(): void
    {
        $p = $this->product();
        $this->variant($p, VariantCondition::Used, ['article' => 'LATE', 'sort' => 5]);
        $this->variant($p, VariantCondition::New, ['article' => 'FIRST', 'sort' => 1]);
        $this->variant($p, VariantCondition::New, ['article' => 'TIE', 'sort' => 1]);

        $f = $this->fresh($p);
        $this->assertNull($f->main_variant_id);
        $this->assertSame('FIRST', $f->article);
        $this->assertSame('FIRST', $f->mainVariant()->article);
    }

    public function test_with_main_variant_id_the_fallback_is_not_used(): void
    {
        $p = $this->product();
        $this->variant($p, VariantCondition::New, ['article' => 'FIRST-BY-SORT', 'sort' => 1]);
        $main = $this->variant($p, VariantCondition::New, ['article' => 'LEGACY-MAIN', 'sort' => 9]);
        $p->update(['main_variant_id' => $main->id]);

        $this->assertSame('LEGACY-MAIN', $this->fresh($p)->article);

        // Legacy names a variant with no article: still empty, no fallback.
        $blank = $this->variant($p, VariantCondition::New, ['article' => null, 'sort' => 10]);
        $p->update(['main_variant_id' => $blank->id]);
        $this->assertNull($this->fresh($p)->article);
    }

    public function test_a_product_without_variants_has_no_article_and_no_price_rather_than_zero_or_an_error(): void
    {
        $f = $this->fresh($this->product());

        $this->assertNull($f->mainVariant());
        $this->assertNull($f->article);
        $this->assertNull($f->price);
    }

    public function test_deleting_the_main_variant_hands_the_answer_to_the_first_by_order(): void
    {
        $p = $this->product();
        $a = $this->variant($p, VariantCondition::New, ['article' => 'A', 'sort' => 1]);
        $b = $this->variant($p, VariantCondition::New, ['article' => 'B', 'sort' => 2]);
        $p->update(['main_variant_id' => $b->id]);
        $this->assertSame('B', $this->fresh($p)->article);

        $b->delete();

        $f = $this->fresh($p);
        $this->assertNull($f->main_variant_id, 'FK ON DELETE SET NULL');
        $this->assertSame('A', $f->article);
        $this->assertSame($a->id, $f->mainVariant()->id);
    }
}
