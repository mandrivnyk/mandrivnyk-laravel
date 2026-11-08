<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-619, the owner's review of 04.11 about SIZE - not weight, not colour. The theme was drawn small: the body
 * at 15 px, the utility strip and the language switch at 11 (10 on a phone), the footer at 12, the search
 * field at 13 and the two dates at 14.
 *
 * One of those is a defect rather than a preference, and it is the only one a reader would call a bug: iOS
 * Safari ZOOMS the whole page when a field smaller than 16 px takes focus, and the visitor is left on a
 * sideways page he never asked for. So on a phone the three fields are 16 px; on a wide screen they keep the
 * size the design draws.
 *
 * Why a browser: a size is what the cascade computes, and these rules live in two places (the theme and its
 * phone block) with the storefront's own frame underneath. Reading the stylesheet would say what is written,
 * not what wins. The page is also asked not to slide sideways, because bigger fields are the one way this
 * change could break the narrow screen.
 */
class SolarTypeSizesTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const READ = <<<'JS'
        const px = el => el ? Math.round(parseFloat(getComputedStyle(el).fontSize)) : null;
        return [{
            viewport: window.innerWidth,
            page: document.documentElement.scrollWidth,
            body: px(document.body),
            // P-630: the chrome of this page is v3's now, with the audited scale of that kit; what the owner
            // raised on 04.11 was the CONTENT of the category, and that is what is read here. The utility
            // strip and the footer of the first solar no longer exist to be measured.
            language: px(document.querySelector('[aria-label="language"] a')),
            search: px(document.querySelector('.search input')),
            // P-644: the three cards and their words moved OUT of `.ct-intro` and under the list of
            // products, so on a section with no text of its own the intro has no paragraph left. The prose
            // is still on the page - `.ct-info-grid` is where it went - and that is what this adds. The
            // claim is unchanged: the words of the page are read at 16 or more.
            prose: px(document.querySelector('.ct-editorial p, .ct-intro p, .ct-info-grid p, .seo-landing p')),
        }];
    JS;

    public function test_the_theme_is_set_big_enough_to_read_and_its_fields_do_not_zoom_a_phone(): void
    {
        $this->category('solar-type', uk: 'Намети');

        $this->browse(function (Browser $browser) {
            foreach ([1440, 375] as $width) {
                $this->viewport($browser, $width, 900);
                // P-629: the home wears v3 now, which has an audited scale of its own. What is measured here
                // is the scale of the SOLAR theme of P-619 - the one the owner raised on 04.11 - and the
                // category still wears it. When P-630 carries v3 there too, this moves with it or goes.
                $browser->visit('http://'.config('sites.prokat.host').':8000/category/solar-type/')->assertPresent('.sn-container');
                $seen = $browser->script(self::READ)[0][0];

                fwrite(STDERR, "\nP-619 type at {$width} px: ".json_encode($seen)."\n");

                $this->assertSame($width, $seen['viewport']);
                $this->assertLessThanOrEqual($seen['viewport'], $seen['page'], 'the page slides sideways');

                $this->assertSame(16, $seen['body'], 'the body is the browser\'s own default size, not a point below it');
                $this->assertGreaterThanOrEqual(12, $seen['language'], 'the language switch is under the legible floor');
                // The chips need a child category to exist; `SolarCategoryTest` has one and measures them.
                $this->assertGreaterThanOrEqual(16, $seen['prose'], 'the prose of the page (the owner, 04.11)');

                if ($width === 375) {
                    // The whole of the claim: anything under 16 px here zooms the page on iOS. The two date
                    // fields moved to the v3 home with the redesign (P-629) and `SolarHomeTest` asks them
                    // there; this page has the search.
                    $this->assertGreaterThanOrEqual(16, $seen['search'], 'the search field zooms an iPhone');
                }
            }
        });
    }
}
