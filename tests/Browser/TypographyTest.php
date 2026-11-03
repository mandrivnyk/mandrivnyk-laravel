<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-465: the type of the storefront as the computed style of a real Chrome says it, against the numbers of the live site
 * (prokat site.min.css + bootstrap-custom.min.css, measured 25.10): h1 32 / h2 26 / h3 20 px wide, 27 / 23 / 19 at 767 px and
 * narrower, weight 700, line-height 1.25. The one place the narrow screen stays below the live site is h1 (25 px, not 27):
 * 27 pushes the price of the product page to 814 px of the 812 the P-450 guard allows (see the card). The search button has
 * the page's own font, not the browser's 13.33 px. The links stay green: that is the owner's decision (P-452), not a slip.
 * Bare h1, h2 and h3 are put into the page so the stylesheet is what is measured, not what a template happens to use.
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/favourites/` - one that still
 * wears it, needs no fixture and is not rate-limited (the sign-in page is, and twenty guards knocking
 * on it turned the browser suite red with 429s). The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
 */
class TypographyTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    public function test_headings_are_set_as_on_the_live_site_and_the_search_button_has_the_pages_font(): void
    {
        $category = $this->category('type-cat');
        $product = $this->product('type-tent', uk: 'Прокат намету');
        $category->products()->attach($product->id, ['sort' => 0]);
        $product->update(['catalogue_category_id' => $category->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 2]);
        foreach ([1, 2] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => $day * 100]);
        }
        $host = 'http://'.config('sites.prokat.host').':8000';

        $expected = [
            1280 => ['h1' => '32px', 'h2' => '26px', 'h3' => '20px'],
            375 => ['h1' => '25px', 'h2' => '23px', 'h3' => '19px'],
        ];

        $this->browse(function (Browser $browser) use ($host, $expected) {
            foreach ($expected as $width => $sizes) {
                $this->viewport($browser, $width, 900);
                $browser->visit($host.'/favourites/')->assertPresent('.site-search__button');
                $m = $browser->script(<<<'JS'
                    const main = document.querySelector('main');
                    const out = {};
                    for (const tag of ['h1', 'h2', 'h3']) {
                        const el = document.createElement(tag);
                        el.textContent = 'x';
                        main.appendChild(el);
                        const s = getComputedStyle(el);
                        out[tag] = {size: s.fontSize, weight: s.fontWeight, line: s.lineHeight};
                        el.remove();
                    }
                    const a = document.createElement('a');
                    a.href = '/';
                    a.textContent = 'x';
                    main.appendChild(a);
                    out.link = getComputedStyle(a).color;
                    a.remove();
                    out.button = getComputedStyle(document.querySelector('.site-search__button')).fontSize;
                    out.field = getComputedStyle(document.querySelector('.site-search__field')).fontSize;
                    return [out];
                JS)[0][0];

                foreach ($sizes as $tag => $size) {
                    $this->assertSame($size, $m[$tag]['size'], "{$tag} at {$width}");
                    $this->assertSame('700', $m[$tag]['weight'], "{$tag} weight at {$width}");
                    $this->assertEqualsWithDelta(1.25 * (float) $size, (float) $m[$tag]['line'], 0.01, "{$tag} line-height at {$width} is 1.25");
                }
                $this->assertSame('rgb(46, 125, 50)', $m['link'], 'the links are green at '.$width.': the owner decided it (P-452)');
                $this->assertSame('16px', $m['button'], 'the search button has the page font, not the browser 13.33px');
                $this->assertSame($m['field'], $m['button']);
            }
        });
    }
}
