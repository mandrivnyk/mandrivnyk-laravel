<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductRelation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-477, the owner's decision of 2026-10-25 (it replaces P-467's two tiles): every LIST - the row of a category, and the tile of the home
 * page, the two sliders of a product, the cart's suggestions, a search and a tag - writes the deposit as three lines with the sums
 * (`Застава (або): 2 000 грн / - вод. посв. + 1 000 грн / - закорд. паспорт (біом.) + 1 000 грн`); the product page's main block keeps
 * its one line (it matches production). The word "гроші" is not on the storefront at all. Every surface here is a real request,
 * and the same product is on all of them.
 */
class TheDepositIsThreeLinesOnEveryListTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const THREE = 'Застава (або): 2 000 грн - вод. посв. + 1 000 грн - закорд. паспорт (біом.) + 1 000 грн';

    private function priced(string $slug): CatalogueProduct
    {
        $product = $this->product($slug);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 20, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 2000, 'is_available' => true, 'sort' => 0]);

        return $product;
    }

    /** @return list<string> the text of every deposit paragraph on the page */
    private function deposits(string $html): array
    {
        preg_match_all('~<p class="deposit">(.*?)</p>~s', $html, $m);

        return array_map(fn (string $p) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($p)))), $m[1]);
    }

    private function page(string $path): string
    {
        return $this->get($this->at($path))->assertOk()->getContent();
    }

    public function test_a_category_a_search_and_a_tag_write_three_lines_in_both_languages(): void
    {
        $product = $this->priced('tile');
        $this->category('cat')->products()->attach($product->id, ['sort' => 0]);
        $tag = CatalogueTag::create([]);
        $tag->translations()->create(['locale' => 'uk', 'name' => 'мітка']);
        $tag->translations()->create(['locale' => 'ru', 'name' => 'метка']);
        $tag->products()->attach([$product->id]);

        foreach (['/category/cat/', '/search/?query=tile', '/tag/'.rawurlencode('мітка').'/'] as $path) {
            $this->assertSame([self::THREE], $this->deposits($this->page($path)), $path);
            $this->assertStringNotContainsString('гроші', $this->page($path), $path);
            $this->assertStringNotContainsString('АБО', $this->page($path), $path);
        }
        $ru = 'Залог (или): 2 000 грн - вод. права + 1 000 грн - загр. паспорт (биом.) + 1 000 грн';
        $this->assertSame([$ru], $this->deposits($this->page('/ru/category/cat/')));
        $this->assertSame([$ru], $this->deposits($this->page('/ru/tag/'.rawurlencode('метка').'/')));
    }

    public function test_the_home_page_the_two_sliders_and_the_cart_write_three_lines_too(): void
    {
        $tile = $this->priced('tile');
        $main = $this->priced('main');
        $up = $this->priced('up');
        $promo = CatalogueCollection::create(['legacy_id' => 'promo', 'slug' => 'promo', 'sort' => 2]);
        $promo->translations()->create(['locale' => 'uk', 'name' => 'Промо']);
        $promo->entries()->create(['catalogue_product_id' => $tile->id, 'sort' => 0, 'legacy_id' => 'promo:1']);
        CatalogueProductRelation::create(['catalogue_product_id' => $main->id, 'related_product_id' => $tile->id, 'kind' => 'cross']);
        CatalogueProductRelation::create(['catalogue_product_id' => $main->id, 'related_product_id' => $up->id, 'kind' => 'up']);

        $home = $this->page('/');
        $this->assertSame([self::THREE], $this->deposits($home), 'home');
        $this->assertStringNotContainsString('гроші', $home, 'P-477: the word is gone from the home page');

        $product = $this->deposits($this->page('/product/main/'));
        $this->assertSame(['Застава: 2 000 грн АБО Водійські права + 1 000 грн АБО Закордонний паспорт (біометричний) + 1 000 грн', self::THREE, self::THREE], $product, 'the main block (full names, P-464) and then the two sliders');

        $this->post($this->at('/cart/add/'), ['product' => 'main', 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1]);
        $cart = $this->deposits($this->page('/cart/'));
        $this->assertSame([self::THREE, self::THREE], $cart, 'the cart suggestions');
    }
}
