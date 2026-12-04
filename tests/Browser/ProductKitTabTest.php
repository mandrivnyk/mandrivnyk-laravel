<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueProduct;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-655 (the owner, 04.12): the «Комплектація» tab, in a real Chrome and with the script off.
 *
 * Why a browser. The tabs of this page are radio buttons and a stylesheet (P-459, ADR 0033), so what
 * «switching» means is the browser's own answer: a `:checked ~` rule showing one panel and hiding three.
 * A test that reads the HTML sees all four panels in the markup - that is the point of the design - and
 * so cannot tell a working tab strip from a broken one. The fourth tab is where that breaks most easily:
 * every rule of the strip names its ids one by one, and one id left out of one rule shows two panels at
 * once or none.
 *
 * Measured on the same page: the strip does not wrap to a second line with four tabs on it.
 */
class ProductKitTabTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const KIT = '2 дуги у чохлі, 18 кілочків у чохлі, верхній тент, внутрішня кімната';

    private const READ = <<<'JS'
        const strip = document.querySelector('.tabs__strip');
        const shown = [...document.querySelectorAll('.tabs__panel')]
            .filter(p => p.checkVisibility())
            .map(p => p.className.replace('tabs__panel tabs__panel--', ''));
        const tabs = [...strip.querySelectorAll('.tabs__tab')];
        return [{
            shown: shown,
            tabs: tabs.map(t => t.textContent.trim()),
            // One line or two: the strip is a flex row that may wrap, and four tabs is one more than it ever had.
            rows: new Set(tabs.map(t => Math.round(t.getBoundingClientRect().top))).size,
            overflow: Math.round(document.documentElement.scrollWidth - document.documentElement.clientWidth),
        }];
    JS;

    private function tent(): CatalogueProduct
    {
        $category = $this->category('p655-cat', uk: 'Прокат наметів');
        $product = $this->product('p655-tent', uk: 'Намет Alfa 3+1', ru: 'Палатка Alfa 3+1');
        $product->categories()->attach($category->id);
        $product->update(['catalogue_category_id' => $category->id]);
        $product->translations()->where('locale', 'uk')->update(['kit' => self::KIT, 'description' => null]);

        $plain = $this->product('p655-plain', uk: 'Килимок без комплектації');
        $plain->categories()->attach($category->id);
        $plain->update(['catalogue_category_id' => $category->id]);

        return $product;
    }

    public function test_the_kit_tab_opens_its_own_panel_and_closes_the_overview(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 1000);
            $browser->visit('http://'.config('sites.prokat.host').':8000/product/p655-tent/')->assertPresent('#product-tabs');
            $browser->script("document.querySelector('#product-tabs').scrollIntoView({block: 'center'});");
            $browser->pause(300);

            $before = $browser->script(self::READ)[0][0];
            fwrite(STDERR, "\nP-655 before the click: ".json_encode($before, JSON_UNESCAPED_UNICODE)."\n");
            $this->assertSame(['overview'], $before['shown'], 'the overview is the one open at first');
            $this->assertSame(['Огляд', 'Комплектація', 'Характеристики', 'Відгуки (0)'], $before['tabs'], 'four tabs, in the owner\'s order');
            $this->assertSame(1, $before['rows'], 'and they stand on one line');
            $this->assertLessThanOrEqual(0, $before['overflow'], 'the page does not slide sideways');

            $browser->click('label[for="tab-kit"]');
            $browser->pause(200);
            $after = $browser->script(self::READ)[0][0];
            $browser->screenshot('p655-kit-tab-1600');
            fwrite(STDERR, "\nP-655 after the click: ".json_encode($after, JSON_UNESCAPED_UNICODE)."\n");

            $this->assertSame(['kit'], $after['shown'], 'exactly one panel is open, and it is the kit');
            $browser->assertSee(self::KIT);

            // And back: the overview is reachable again, which is the rule that is easiest to leave out.
            $browser->click('label[for="tab-overview"]');
            $browser->pause(200);
            $this->assertSame(['overview'], $browser->script(self::READ)[0][0]['shown']);
        });
    }

    public function test_a_product_without_a_kit_keeps_the_three_tabs_it_had(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 1000);
            $browser->visit('http://'.config('sites.prokat.host').':8000/product/p655-plain/')->assertPresent('#product-tabs');
            $browser->script("document.querySelector('#product-tabs').scrollIntoView({block: 'center'});");
            $browser->pause(300);

            $seen = $browser->script(self::READ)[0][0];
            fwrite(STDERR, "\nP-655 a product with no kit: ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");
            $browser->screenshot('p655-no-kit-1600');

            $this->assertSame(['Огляд', 'Характеристики', 'Відгуки (0)'], $seen['tabs']);
            $this->assertSame(['overview'], $seen['shown']);
        });
    }
}
