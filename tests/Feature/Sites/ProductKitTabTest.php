<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProduct;
use Database\Seeders\ProductKitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-655 (the owner, 04.12): «Комплектація» is a field of the product and a tab of its page.
 *
 * What is held here is the part a browser cannot be asked about: that the tab exists ONLY for a product
 * that has one, that its words are gone from «Огляд» where they used to live, that the page says them in
 * its own language and never borrows the other (ADR 0009), and that the demonstrator the owner asked for
 * moves the sentence instead of copying it.
 *
 * Why the emptiness matters as much as the text: the field starts empty on every one of the 198 products,
 * and will stay so on most of them - the owner fills it where there is something to say. A tab that opens
 * on an empty panel would therefore be the ORDINARY case, not the rare one.
 */
class ProductKitTabTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function tent(?string $uk = null, ?string $ru = null, ?string $description = null): CatalogueProduct
    {
        $product = $this->product('p655-tent', uk: 'Намет Alfa 3+1', ru: 'Палатка Alfa 3+1');

        foreach (['uk' => $uk, 'ru' => $ru] as $locale => $kit) {
            $product->translations()->where('locale', $locale)->update(['kit' => $kit, 'description' => $description]);
        }

        return $product;
    }

    private function page(string $locale = ''): string
    {
        return $this->get($this->at($locale.'/product/p655-tent/'))->assertOk()->getContent();
    }

    public function test_a_product_with_a_kit_gets_a_fourth_tab_that_says_it(): void
    {
        $this->tent(uk: '2 дуги у чохлі, 18 кілочків у чохлі, верхній тент', ru: '2 дуги в чехле, 18 колышков в чехле');

        $html = $this->page();

        $this->assertStringContainsString('type="radio" name="product-tab" id="tab-kit"', $html, 'a radio of its own');
        $this->assertStringContainsString('for="tab-kit">Комплектація<', $html, 'and a label that names it');
        $this->assertStringContainsString('2 дуги у чохлі, 18 кілочків у чохлі, верхній тент', $html);
        $this->assertStringContainsString('tabs__panel--kit', $html, 'the panel is in the markup, not fetched on a click');
        // «Огляд» stays the open one: the kit is a reference, the overview is what the page is about.
        $this->assertStringContainsString('id="tab-overview" checked', $html);
        $this->assertStringNotContainsString('id="tab-kit" checked', $html);

        $ru = $this->page('/ru');
        $this->assertStringContainsString('for="tab-kit">Комплектация<', $ru);
        $this->assertStringContainsString('2 дуги в чехле, 18 колышков в чехле', $ru);
    }

    public function test_a_product_without_a_kit_has_no_tab_at_all(): void
    {
        $this->tent();

        $html = $this->page();

        $this->assertStringNotContainsString('tab-kit', $html, 'no radio and no label');
        $this->assertStringNotContainsString('tabs__panel--kit', $html, 'and no empty panel either');
        // The other three are untouched: this card adds a tab, it does not rearrange the page.
        foreach (['tab-overview', 'tab-specs', 'tab-reviews'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, $id);
        }
    }

    public function test_the_kit_of_the_other_language_is_never_borrowed(): void
    {
        // ADR 0009, as `summary()` and `description()` already do it: a text in the wrong language is worse
        // than none. Only the Russian side is filled here.
        $this->tent(ru: '2 дуги в чехле');

        $this->assertStringNotContainsString('tab-kit', $this->page(), 'the Ukrainian page has none, so it shows none');
        $this->assertStringContainsString('2 дуги в чехле', $this->page('/ru'));
    }

    public function test_the_demonstrator_moves_the_sentence_out_of_the_description_and_runs_twice_safely(): void
    {
        $sentence = ProductKitSeeder::KIT['uk'];
        $product = $this->product(ProductKitSeeder::SLUG, uk: 'Намет Alfa 3+1', ru: 'Палатка Alfa 3+1');
        $product->translations()->where('locale', 'uk')->update(['description' => $sentence]);
        $product->translations()->where('locale', 'ru')->update(['description' => ProductKitSeeder::KIT['ru']]);

        $this->seed(ProductKitSeeder::class);

        $uk = $product->translations()->where('locale', 'uk')->first();
        $this->assertSame($sentence, $uk->kit, 'the words are in the new field');
        $this->assertNull($uk->description, 'and gone from the old one - a move, not a copy');

        // Twice changes nothing, and a word the owner has typed since is his.
        $product->translations()->where('locale', 'uk')->update(['description' => 'Власний опис, написаний після сидера.']);
        $this->seed(ProductKitSeeder::class);
        $this->assertSame('Власний опис, написаний після сидера.', $product->translations()->where('locale', 'uk')->first()->description);
    }

    public function test_the_kit_is_the_products_own_column_and_not_the_legacy_reference(): void
    {
        // `extra_info` is the legacy's `prokat_extra_info` («Тент: 3000 мм; Кількість місць: 3+1»), written by
        // the import and compared with legacy 1:1. The two are different fields of different owners, and this
        // card touched neither the column nor the import.
        $this->assertTrue(Schema::hasColumn('catalogue_product_translations', 'kit'));
        $this->assertTrue(Schema::hasColumn('catalogue_product_translations', 'extra_info'));

        $product = $this->tent(uk: 'Комплектація', ru: 'Комплектация');
        DB::table('catalogue_product_translations')
            ->where('catalogue_product_id', $product->id)->where('locale', 'uk')
            ->update(['extra_info' => 'Тент: 3000 мм; Кількість місць: 3+1']);

        $html = $this->page();
        $this->assertStringContainsString('Комплектація', $html);
        $this->assertStringNotContainsString('Тент: 3000 мм', $html, 'the legacy reference line is not printed by this card');
    }
}
