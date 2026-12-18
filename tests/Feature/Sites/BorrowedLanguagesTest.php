<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\StaticPage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\ContentLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-676 (ADR 0041): `/de/` and `/en/` answer, and they answer in Ukrainian until somebody writes
 * German and English.
 *
 * The owner decided this on 18.12 and it is an exception to ADR 0009, which says a missing
 * translation is never filled in from another language. The exception is scoped: it holds for the
 * languages in `config('locales.borrow_default')` and for nothing else, and uk and ru are checked
 * here too - their pages must not have moved by a word.
 *
 * Every test goes through a real HTTP request: the prefix, the middleware and the trailing slash
 * are part of what is being checked.
 */
class BorrowedLanguagesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function sellable(string $slug): CatalogueProduct
    {
        $product = $this->product($slug);
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '1000.0000',
            'is_available' => true, 'sort' => 0,
        ]);
        RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);

        return $product;
    }

    public function test_the_two_new_languages_are_served_and_do_not_pretend_to_have_pages_of_their_own(): void
    {
        $this->assertSame(['uk', 'ru', 'de', 'en'], ContentLocale::served());
        $this->assertSame(['uk', 'ru'], ContentLocale::withOwnPages());
        $this->assertTrue(ContentLocale::borrows('de'));
        $this->assertTrue(ContentLocale::borrows('en'));
        $this->assertFalse(ContentLocale::borrows('ru'), 'Russian has its own texts and ADR 0009 holds for it');
        $this->assertFalse(ContentLocale::borrows('uk'), 'the default language borrows from nobody');
    }

    public function test_a_product_page_answers_under_every_prefix_and_shows_german_where_there_is_german(): void
    {
        $product = $this->sellable('alfa-3');
        $product->translations()->create(['locale' => 'de', 'name' => 'Zelt Alfa 3']);

        $this->get($this->at('/product/alfa-3/'))->assertOk()->assertSee('Товар alfa-3');
        $this->get($this->at('/ru/product/alfa-3/'))->assertOk()->assertSee('Товар ru alfa-3');
        $this->get($this->at('/de/product/alfa-3/'))->assertOk()->assertSee('Zelt Alfa 3');
        // No English name: the Ukrainian one, not the Russian one and not the slug.
        $this->get($this->at('/en/product/alfa-3/'))->assertOk()->assertSee('Товар alfa-3');
    }

    public function test_a_page_with_no_translation_at_all_answers_200_in_ukrainian_rather_than_404(): void
    {
        $this->sellable('nothing-but-ukrainian');

        foreach (['/de/product/nothing-but-ukrainian/', '/en/product/nothing-but-ukrainian/'] as $path) {
            $response = $this->get($this->at($path));

            $response->assertOk();
            $response->assertSee('Товар nothing-but-ukrainian');
        }
    }

    public function test_the_words_of_the_frame_are_ukrainian_on_a_borrowed_page_and_not_the_keys(): void
    {
        $this->sellable('frame-words');

        $body = $this->get($this->at('/de/product/frame-words/'))->assertOk()->getContent();

        // Measured 18.12: without the fallback of SetStorefrontLocale this said «sites.menu.home»,
        // because `lang/de` does not exist and the application's fallback is `en`, which has no
        // directory either.
        $this->assertStringNotContainsString('sites.menu.', $body, 'the frame printed translation keys');
        $this->assertStringContainsString(__('sites.menu.home', [], 'uk'), $body);
    }

    public function test_a_borrowed_page_is_not_advertised_as_a_version_of_itself(): void
    {
        $this->sellable('hreflang-check');

        $body = $this->get($this->at('/de/product/hreflang-check/'))->assertOk()->getContent();

        // P-677 decides what these pages say to an index. Until then they claim nothing: no
        // hreflang entry of their own, and a canonical pointing at the page they actually serve.
        $this->assertStringNotContainsString('hreflang="de"', $body);
        $this->assertStringNotContainsString('hreflang="en"', $body);
        $this->assertStringContainsString('<link rel="canonical" href="http://'.config('sites.prokat.host').'/product/hreflang-check/"', $body);
    }

    public function test_the_russian_and_ukrainian_pages_advertise_each_other_exactly_as_before(): void
    {
        $this->sellable('untouched');

        foreach (['/product/untouched/', '/ru/product/untouched/'] as $path) {
            $body = $this->get($this->at($path))->assertOk()->getContent();

            $this->assertStringContainsString('hreflang="uk"', $body);
            $this->assertStringContainsString('hreflang="ru"', $body);
            $this->assertStringNotContainsString('hreflang="de"', $body);
            $this->assertStringContainsString('<link rel="canonical" href="http://'.config('sites.prokat.host').$path.'"', $body);
        }
    }

    public function test_the_sitemap_lists_only_the_languages_with_pages_of_their_own(): void
    {
        $this->sellable('in-the-map');

        $xml = $this->get($this->at('/sitemap.xml'))->assertOk()->getContent();

        $this->assertStringContainsString('/product/in-the-map/', $xml);
        $this->assertStringContainsString('/ru/product/in-the-map/', $xml);
        $this->assertStringNotContainsString('/de/', $xml, 'a borrowed address is not offered to an index');
        $this->assertStringNotContainsString('/en/', $xml);
    }

    public function test_a_static_page_answers_under_a_borrowed_prefix_at_the_default_languages_slug(): void
    {
        $page = StaticPage::create(['is_published' => true]);
        $page->translations()->create(['locale' => 'uk', 'slug' => 'kontakti/', 'name' => 'Контакти', 'content' => '<p>Київ</p>']);
        $page->translations()->create(['locale' => 'ru', 'slug' => 'kontakty/', 'name' => 'Контакты', 'content' => '<p>Киев</p>']);

        $this->get($this->at('/kontakti/'))->assertOk()->assertSee('Контакти');
        $this->get($this->at('/ru/kontakty/'))->assertOk()->assertSee('Контакты');
        // The Ukrainian slug under the German prefix: the address of a page belongs to its language
        // (P-312), and a borrowing language has none of its own yet.
        $this->get($this->at('/de/kontakti/'))->assertOk()->assertSee('Контакти');
        // And the Russian slug is NOT a German address: the chain is its own language, then the default.
        $this->get($this->at('/de/kontakty/'))->assertNotFound();
    }

    public function test_the_texts_of_the_older_languages_are_still_their_own(): void
    {
        $product = $this->sellable('texts');
        $product->translations()->where('locale', 'uk')->update(['description' => '<p>Опис українською</p>']);

        // ADR 0009 holds where it held: the Russian page has no description of its own and invents none.
        $this->get($this->at('/product/texts/'))->assertOk()->assertSee('Опис українською', false);
        $this->get($this->at('/ru/product/texts/'))->assertOk()->assertDontSee('Опис українською', false);
        // The borrowing language does take it - that is the owner's decision of 18.12.
        $this->get($this->at('/de/product/texts/'))->assertOk()->assertSee('Опис українською', false);
    }
}
