<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductRelation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Catalogue\DepositText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-477, the owner's decision of 2026-10-25 (it replaces P-467's two tiles): every LIST - the row of a category, and the tile of the home
 * page, the two sliders of a product, the cart's suggestions, a search and a tag - writes the deposit as three lines with the sums; the
 * product page's main block keeps its one line (it matches production). The word "гроші" is not on the storefront at all.
 *
 * P-492, the owner's words of 2026-10-26, change the WORDS and not the three lines: every surface now prints the one text of
 * {@see DepositText} - `Застава: 2 000 грн АБО вод. посв. + 1 000 грн АБО …` - with the short document
 * names a tile's 249 px box can hold, and the three lines of a list are now a CSS modifier (`deposit--lines`) instead of a `<br>`
 * and a "- ". So this file holds BOTH claims at once: a list still shows three lines, and the words are the same as the product
 * page's, which is what "the same in every place" means. The one thing P-477 asked for that is gone: the dash.
 */
class TheDepositIsThreeLinesOnEveryListTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** The one text, as every surface prints it (P-492). On a list the parts stand on their own lines, which is CSS, not words. */
    private const THREE = 'Застава: 2 000 грн АБО вод. посв. + 1 000 грн АБО закорд. паспорт (біом.) + 1 000 грн';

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
        preg_match_all('~<p class="deposit[^"]*">(.*?)</p>~s', $html, $m);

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
            $this->assertStringContainsString('deposit--lines', $this->page($path), $path.': three lines, by CSS (P-477 kept, P-492 words)');
        }
        $ru = 'Залог: 2 000 грн ИЛИ вод. права + 1 000 грн ИЛИ загр. паспорт (биом.) + 1 000 грн';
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

        // P-629, the owner's review of 06.11, which REVERSES the departure P-619 made on 03.11. That
        // departure let the home page's tile print the sum alone - «Застава: 2 000 грн» - and the owner has
        // decided it misstates the shop: the deposit here is a CHOICE between money and a document, and a
        // bare sum is not the offer. So the home tile says what every other list says, word for word.
        // What it still does NOT take is the three-line SHAPE (`deposit--lines`, P-477): in a column of
        // 230 px that block is seven lines, and the words, not the shape, were what the owner asked for.
        $home = $this->page('/');
        // P-629 (his twelfth note of the same day): and the link to the terms stands at the END of that line,
        // inside the deposit's own paragraph, instead of on a line below it - so it is read here too.
        $this->assertSame([self::THREE.' Умови'], $this->deposits($home), 'the home tile says the whole deposit, as every other list does, and ends with the terms');
        $this->assertStringNotContainsString('deposit--lines', $home, 'the words, not the three-line block: the card is a narrow column');
        $this->assertStringNotContainsString('гроші', $home, 'P-477: the word is gone from the home page');

        $product = $this->deposits($this->page('/product/main/'));
        $this->assertSame([self::THREE, self::THREE, self::THREE], $product, 'P-492: the main block says the SAME words as the two sliders beside it - that is "the same in every place"');

        $this->post($this->at('/cart/add/'), ['product' => 'main', 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1]);
        // P-493: the cart's own deposit is the STRIP under the table - the same three lines, and the label
        // says it is the whole cart's. The two after it are the suggestions beside it.
        $cart = $this->deposits($this->page('/cart/'));
        $this->assertSame([str_replace('Застава:', 'Разом застава:', self::THREE), self::THREE, self::THREE], $cart, 'the strip and the cart suggestions');
    }
}
