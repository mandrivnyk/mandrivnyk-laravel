<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesAMenuFixture;
use Tests\DuskTestCase;

/**
 * P-451: the menu of the storefront in a real Chrome. The Feature test counts links in the markup; what only a browser
 * says is whether the bar and the catalogue can be USED: a details opens by a click, the dots reveal the rest, the page
 * does not slide sideways at 375 px, and the blog links lead to pages that answer.
 */
class StorefrontMenuTest extends DuskTestCase
{
    use CreatesAMenuFixture;

    private function base(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    public function test_on_a_wide_screen_the_dots_open_the_rest_the_catalogue_opens_its_sections_and_the_blog_links_answer(): void
    {
        $this->menuFixture();
        $this->product('mn-prod');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 800);
            $browser->visit($this->base().'/product/mn-prod/')
                ->assertVisible('.catalogue-bar a[href="/category/mn-tents/"]')
                ->assertMissing('.catalogue-bar__more a[href="/category/remont-turisticheskogo-snaryazheniya/"]');

            // the dots: the rest of the roots is hidden until they are pressed
            $browser->click('.catalogue-bar__more summary')
                ->assertVisible('.catalogue-bar__more a[href="/category/remont-turisticheskogo-snaryazheniya/"]');

            // the list floats over the page, so it is closed again before the side is used
            $browser->click('.catalogue-bar__more summary')->assertMissing('.catalogue-bar__more a[href="/category/remont-turisticheskogo-snaryazheniya/"]');

            // the side catalogue: a root opens its sub-section, which opens its own
            $browser->assertVisible('.side__catalogue a[href="/category/mn-tents/"]')
                ->assertMissing('.side__catalogue a[href="/category/mn-tent-2/"]')
                ->click('.side__catalogue details > summary > .side__toggle')
                ->assertVisible('.side__catalogue a[href="/category/mn-tent-2/"]')
                ->assertMissing('.side__catalogue a[href="/category/mn-tent-2-light/"]')
                ->click('.side__catalogue details details > summary > .side__toggle')
                ->assertVisible('.side__catalogue a[href="/category/mn-tent-2-light/"]')
                ->assertVisible('.side__apart a[href="/category/remont-turisticheskogo-snaryazheniya/"]');

            // the blog block: three posts with dates, the link to all of them, every link answers 200
            $browser->assertVisible('.side__blog')->assertSeeIn('.side__blog', 'Усі записи')->assertSeeIn('.side__blog', '21 квітня 2024');
            // synchronous requests: Dusk's script() returns at once and cannot wait for a promise
            [[$hrefs, $statuses]] = $browser->script(<<<'JS'
                const hrefs = [...document.querySelectorAll('.side__blog a')].map(a => a.getAttribute('href'));
                const statuses = hrefs.map(h => { const x = new XMLHttpRequest(); x.open('GET', h, false); x.send(); return x.status; });
                return [hrefs, statuses];
            JS);
            $this->assertCount(4, $hrefs, 'three posts and the link to all of them');
            $this->assertSame([200, 200, 200, 200], $statuses, 'every link of the blog block answers 200: '.json_encode($hrefs));
            $this->assertSame('/turistichniy-prokat-mandrivnyk/', end($hrefs));
            $browser->screenshot('storefront-menu-wide');
        });
    }

    public function test_at_375_px_the_page_stays_put_and_the_menu_can_be_used(): void
    {
        $this->menuFixture();
        $this->product('mn-prod');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit($this->base().'/product/mn-prod/')->assertVisible('.catalogue-bar a[href="/category/mn-tents/"]');

            [[$pageWidth, $viewport, $barRight]] = $browser->script(<<<'JS'
                const dots = document.querySelector('.catalogue-bar__more summary');
                dots.click();
                const list = document.querySelector('.catalogue-bar__more ul').getBoundingClientRect();
                return [document.documentElement.scrollWidth, window.innerWidth, list.right];
            JS);
            $this->assertSame(375, $viewport);
            $this->assertLessThanOrEqual($viewport, $pageWidth, "the page slides sideways: {$pageWidth} px in a {$viewport} px window");
            $this->assertLessThanOrEqual($viewport, $barRight + 0.5, 'the list behind the dots is cut off by the right edge of the screen');
            $browser->assertVisible('.catalogue-bar__more a[href="/category/remont-turisticheskogo-snaryazheniya/"]');

            $browser->scrollIntoView('.side__catalogue')->click('.side__catalogue details > summary > .side__toggle')
                ->assertVisible('.side__catalogue a[href="/category/mn-tent-2/"]')
                ->scrollIntoView('.side__blog')->assertVisible('.side__blog')->screenshot('storefront-menu-narrow');
            $this->assertLessThanOrEqual(375, $browser->script('return document.documentElement.scrollWidth')[0], 'opening the catalogue pushed the page sideways');

            // a link of the menu leads somewhere: the section's own page
            $browser->click('.side__catalogue a[href="/category/mn-tent-2/"]')->assertPathIs('/category/mn-tent-2/');
        });
    }
}
