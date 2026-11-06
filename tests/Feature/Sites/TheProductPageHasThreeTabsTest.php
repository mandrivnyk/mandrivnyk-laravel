<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesFilterableCategory;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-459, the owner's return of 25.10: the three tabs of production's product page - «Огляд», «Характеристики»,
 * «Відгуки» - handwritten, with no library and no script (ADR 0033).
 *
 * What is held here is the part a browser cannot be asked about: that the markup carries ALL THREE panels, so a
 * search engine loses nothing and a reader with JavaScript off loses nothing either; that the reviews tab is a
 * count with no form; and that the four explanations of how renting works stand in «Огляд» with the words we
 * already had, not words written for this card.
 */
class TheProductPageHasThreeTabsTest extends TestCase
{
    use CreatesFilterableCategory;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function furnished(): CatalogueProduct
    {
        $product = $this->product('p459-tabs', uk: 'Намет із вкладками');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3700, 'is_available' => true, 'sort' => 0]);
        // Nine characteristics, so the short list of seven has a road to the rest.
        $category = $this->category('p459-cat', uk: 'Намети');
        $category->products()->attach($product->id, ['sort' => 0]);
        foreach (range(1, 9) as $n) {
            $attribute = $this->characteristic($category, "oznaka-{$n}", AttributeValueType::Varchar, "Ознака {$n}");
            $this->give($product, $attribute, $this->option($attribute, "Значення {$n}"));
        }

        return $product;
    }

    private function page(string $locale = ''): string
    {
        return $this->get($this->at($locale.'/product/p459-tabs/'))->assertOk()->getContent();
    }

    public function test_the_three_tabs_are_radios_and_labels_so_they_need_no_script(): void
    {
        $this->furnished();
        $html = $this->page();

        foreach (['tab-overview', 'tab-specs', 'tab-reviews'] as $id) {
            $this->assertStringContainsString('type="radio" name="product-tab" id="'.$id.'"', $html, $id);
            $this->assertStringContainsString('for="'.$id.'"', $html, $id.': its tab is a label');
        }
        $this->assertStringContainsString('id="tab-overview" checked', $html, 'the overview is the one open at first');

        // Nothing about the tabs is scripted: the page's two scripts are the gallery and the calculator, as before.
        preg_match_all('~<script src="/js/([a-z-]+)\.js~', $html, $m);
        // This fixture has no photos, so the gallery's script is absent too: what matters is that the list holds
        // only the two the calculator needs, and nothing for the tabs.
        // P-589 added one script to the FRAME (the bottom bar), so it stands on every page, this one included.
        // P-598 added the side catalogue's own one to the frame as well (it folds the roots on a phone).
        // P-623: the page wears the SOLAR theme now, so `side-catalogue.js` is gone with the frame that
        // carried it and `category-nav.js` stands in its place - the same two duties (the menu, and the
        // column folded on a phone) in the theme the page now wears. Still nothing for the tabs.
        $this->assertSame(['calculator', 'cart-add', 'bottom-bar', 'guest-lists', 'date-input', 'category-nav'], $m[1], 'no script was added for the tabs');
        $this->assertStringNotContainsString('data-tab', $html, 'and no hook for one');
    }

    public function test_the_content_of_all_three_panels_is_in_the_markup(): void
    {
        $this->furnished();
        $html = $this->page();

        // «Характеристики»: every row, though the tab is not the open one
        foreach (range(1, 9) as $n) {
            $this->assertStringContainsString("Значення {$n}", $html, "row {$n} is in the HTML");
        }
        // «Відгуки»: the line is there as well - nothing waits for a click or a request
        $this->assertStringContainsString(__('sites.product.reviews_none', [], 'uk'), $html);
        $this->assertStringContainsString('tabs__panel--reviews', $html);
        $this->assertStringContainsString('tabs__panel--specs', $html);
        $this->assertStringContainsString('tabs__panel--overview', $html);
    }

    public function test_the_reviews_tab_is_a_count_of_zero_and_carries_no_form(): void
    {
        $this->furnished();
        $html = $this->page();

        $this->assertStringContainsString('Відгуки (0)', $html, 'the legacy has none at all (P-445), and the count says so');
        $this->assertStringContainsString('Відгуків поки немає', $html);
        $this->assertStringContainsString('Отзывы (0)', $this->page('/ru'));

        // The FORM is not this card's work: moderation and spam are their own, and nothing here pretends otherwise.
        preg_match('~<div class="tabs__panel tabs__panel--reviews">(.*?)</div>~s', $html, $panel);
        $this->assertStringNotContainsString('<form', $panel[1] ?? '', 'no review form');
        $this->assertStringNotContainsString('<textarea', $panel[1] ?? '');
    }

    public function test_the_overview_explains_how_renting_works_with_words_we_already_had(): void
    {
        $this->furnished();
        $html = $this->page();

        preg_match('~<ul class="product-why">(.*?)</ul>~s', $html, $why);
        $block = $why[1] ?? '';
        $this->assertNotSame('', $block, 'the explanations stand in the overview');

        // Each sentence is quoted from copy that already existed: the landing kits and the legacy's own pickup address.
        $this->assertStringContainsString('Оплата лише за дні прокату', $block);
        $this->assertStringContainsString(__('category_seo.pickup_address', [], 'uk'), $block, 'the pickup line is the legacy setting we already carry');
        $this->assertStringContainsString('Надішлемо Новою Поштою в будь-яке місто України', $block);
        $this->assertStringContainsString('/faq/', $block, 'and the FAQ is a link, as on production');

        $ru = $this->page('/ru');
        $this->assertStringContainsString('Оплата только за дни проката', $ru);
        $this->assertStringContainsString('/ru/', $ru);
    }
}
