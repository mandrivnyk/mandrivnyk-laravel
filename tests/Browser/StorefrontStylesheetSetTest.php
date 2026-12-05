<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;
use Tests\Support\Sites\StorefrontLook;

/**
 * P-657, ADR 0034: the storefront's look is a SET of plain files now, one `<link>` each, and the cascade is
 * their order. Two things only a browser answers.
 *
 * The first is that every file of the set really ARRIVES. A layout that forgot one, or a name misspelt,
 * leaves a 404 that no test reading the disk can see: the rules are all still written, just never served.
 * So each page is asked which sheets the document holds, in which order, and how many rules each of them
 * parsed - a 404 parses none.
 *
 * The second is the ORDER. Two rules of the set are overridden later by rules of EQUAL weight in another
 * file: `body` and `html` of storefront.css against `body { padding-bottom }` and
 * `html { scroll-padding-bottom }` of storefront-nav.css, the room the bottom bar needs. Specificity does
 * not decide those - document order does. Link the files the wrong way round and every page keeps its whole
 * look except that the bar covers its last 56 px, which is exactly the kind of fault a glance walks past.
 *
 * What this does NOT prove, and what proved it instead: that the split moved no rule. That is arithmetic on
 * the disk, and it is in the card - the five files, concatenated in link order, were byte for byte the one
 * file that was (sha256 9fdaa668b1e9a1db11a10598d26018377e8d1dbf9df0a020f6dc1bdf4ad3fdf3, 05.12). The
 * browser then only has to show that the set is served, ordered, and still paints the same pixels.
 */
class StorefrontStylesheetSetTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    /**
     * One property per file of the set, each chosen because only THAT file moves it off the browser's own
     * default - so a file that fails to arrive takes a named value with it. `null` is «this page has no such
     * element», which is itself part of the measurement: the cart has no tabs and the home has no cart line.
     *
     * Measured in Chrome 155 at 1440x1000 on 05.12, before the split and after it, with the same numbers.
     */
    private const LOOK = [
        'головна' => [
            'body overflow-wrap' => 'break-word',          // storefront.css
            '.products list-style-type' => null,           // storefront-catalogue.css
            '.tabs__panel padding-top' => null,            // storefront-catalogue.css
            '.cart__name font-weight' => null,             // storefront-cart.css
            '.cart__tick width' => null,                   // storefront-cart.css
            '.bottom-bar height' => '46px',                // storefront-nav.css
            'body padding-bottom' => '56px',               // storefront-nav.css OVER storefront.css: order
            'html scroll-padding-bottom' => '56px',        // storefront-nav.css OVER storefront.css: order
            'html background-color' => 'rgb(250, 244, 236)', // storefront-solar.css (the base paints #e4e4e4)
        ],
        'категорія' => [
            'body overflow-wrap' => 'break-word',
            '.products list-style-type' => 'none',
            '.tabs__panel padding-top' => null,
            '.cart__name font-weight' => null,
            '.cart__tick width' => null,
            '.bottom-bar height' => '46px',
            'body padding-bottom' => '74px',
            'html scroll-padding-bottom' => '56px',
            'html background-color' => 'rgb(250, 244, 236)',
        ],
        'товар' => [
            'body overflow-wrap' => 'break-word',
            '.products list-style-type' => null,
            '.tabs__panel padding-top' => '16px',
            '.cart__name font-weight' => null,
            '.cart__tick width' => null,
            '.bottom-bar height' => '46px',
            'body padding-bottom' => '74px',
            'html scroll-padding-bottom' => '56px',
            'html background-color' => 'rgb(250, 244, 236)',
        ],
        'кошик' => [
            'body overflow-wrap' => 'break-word',
            '.products list-style-type' => null,
            '.tabs__panel padding-top' => null,
            '.cart__name font-weight' => '600',
            '.cart__tick width' => '24px',
            '.bottom-bar height' => '46px',
            'body padding-bottom' => '74px',
            'html scroll-padding-bottom' => '56px',
            'html background-color' => 'rgb(250, 244, 236)',
        ],
    ];

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    /** A category of rentable products: a tariff each, and a used variant so a line can be put in the cart. */
    private function categoryWithProducts(string $slug, int $count): CatalogueCategory
    {
        $category = $this->category($slug, uk: 'Намети', ru: 'Палатки');

        foreach (range(1, $count) as $i) {
            $product = $this->product(sprintf('%s-m%02d', $slug, $i), uk: "Намет туристичний модель {$i}");
            $category->products()->attach($product->id, ['sort' => $i]);
            $product->update(['catalogue_category_id' => $category->id]);

            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 7]);
            foreach (range(1, 7) as $day) {
                $tariff->tiers()->create(['day' => $day, 'price' => $day * 100]);
            }
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 2400, 'is_available' => true, 'sort' => 0]);
        }

        return $category;
    }

    /** A rental line in the cart, made the way a visitor makes one: the dates of the calculator and the button. */
    private function fillTheCart(Browser $browser, string $slug): void
    {
        $browser->visit($this->origin().'/product/'.$slug.'/')->assertPresent('[data-calculator]');
        $browser->script(<<<'JS'
            const set = (name, value) => {
                const el = document.querySelector(`[data-calculator] input[name="${name}"]`);
                el.value = value;
                el.dispatchEvent(new Event('input', {bubbles: true}));
                el.dispatchEvent(new Event('change', {bubbles: true}));
            };
            set('from', '2031-03-04');
            set('to', '2031-03-07');
        JS);
        $browser->pause(700)->addToTheCart();
    }

    /**
     * @return array{0: array<string, ?string>, 1: list<array{0: string, 1: int}>}
     */
    private function read(Browser $browser): array
    {
        [[$look, $sheets]] = $browser->script(<<<'JS'
            const LOOK = [
                ['body', 'overflow-wrap'],
                ['.products', 'list-style-type'],
                ['.tabs__panel', 'padding-top'],
                ['.cart__name', 'font-weight'],
                ['.cart__tick', 'width'],
                ['.bottom-bar', 'height'],
                ['body', 'padding-bottom'],
                ['html', 'scroll-padding-bottom'],
                ['html', 'background-color'],
            ];
            const look = {};
            for (const [selector, property] of LOOK) {
                const el = document.querySelector(selector);
                look[selector + ' ' + property] = el === null ? null : getComputedStyle(el).getPropertyValue(property);
            }
            const sheets = [...document.styleSheets].map(s => {
                let rules = -1;
                try { rules = s.cssRules.length; } catch (e) { rules = -2; }
                return [(s.href || '').replace(/^https?:\/\/[^/]+/, '').replace(/\?v=\d+$/, ''), rules];
            });
            return [look, sheets];
        JS);

        return [$look, $sheets];
    }

    public function test_every_page_is_served_the_whole_set_in_the_order_the_cascade_needs(): void
    {
        $this->categoryWithProducts('p657', 3);
        $pages = ['головна' => '/', 'категорія' => '/category/p657/', 'товар' => '/product/p657-m01/', 'кошик' => '/cart/'];

        $this->browse(function (Browser $browser) use ($pages) {
            $this->viewport($browser, 1440, 1000);
            $this->fillTheCart($browser, 'p657-m01');

            $seenLook = [];
            $seenSheets = [];
            foreach ($pages as $name => $path) {
                $browser->visit($this->origin().$path)->pause(300);
                [$look, $sheets] = $this->read($browser);
                $seenLook[$name] = $look;
                $seenSheets[$name] = $sheets;
                $browser->screenshot('p657-'.$name);
            }

            foreach ($pages as $name => $path) {
                $hrefs = array_column($seenSheets[$name], 0);
                $this->assertSame(
                    array_map(fn (string $sheet): string => '/css/'.$sheet, StorefrontLook::SHEETS),
                    $hrefs,
                    "{$name}: the set, in the order the cascade needs, and nothing beside it",
                );
                foreach ($seenSheets[$name] as [$href, $rules]) {
                    // A sheet the server answered with 404 parses nothing; one on another origin throws (-2).
                    $this->assertGreaterThan(0, $rules, "{$name}: {$href} brought no rule - a 404, or an empty file");
                }
            }

            // The const above is grouped by FILE, because that is how it is read; the browser hands its object
            // back in its own order, so both sides are sorted before they are compared.
            $expected = self::LOOK;
            foreach ($expected as &$row) {
                ksort($row);
            }
            unset($row);
            foreach ($seenLook as &$row) {
                ksort($row);
            }
            unset($row);

            $this->assertSame($expected, $seenLook, 'the look of the four pages, one property per file of the set');
        });
    }
}
