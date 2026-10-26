<?php

namespace Tests\Browser;

use App\Models\User;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * P-502, P-395: the contents of a long "Проєкт" page are built in the browser from the headings that
 * are actually drawn, so only a browser can say whether they match. The ordinary suite holds the
 * wiring (TocTest); this holds the thing itself.
 *
 * What it asks, and why each one: that the nav lists EVERY heading of the page and in the page's
 * order (a contents that skips one is worse than none, because the reader trusts it); that a link
 * goes where it says; and that the nav is not drawn where there is no room for it beside the text,
 * since a contents that covers what it describes is worse than none.
 */
class TocBrowserTest extends DuskTestCase
{
    /** @return array{list<string>, list<string>} the headings of the page, and the links of the nav */
    private function headingsAndLinks(Browser $browser): array
    {
        $read = <<<'JS'
            const heads = [...document.querySelectorAll('[data-toc] h2')]
                .map(h => (h.textContent || '').replace(/\s+/g, ' ').trim())
                .filter(t => t !== '');
            const links = [...document.querySelectorAll('.adm-toc [data-toc-link]')]
                .map(a => (a.textContent || '').replace(/\s+/g, ' ').trim());
            return [{ heads: heads, links: links }];
        JS;

        $m = $browser->script($read)[0][0];

        return [$m['heads'], $m['links']];
    }

    public function test_the_contents_list_every_heading_of_the_page_in_its_order(): void
    {
        $owner = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($owner) {
            $browser->resize(1440, 900)
                ->loginAs($owner)
                ->visit('/admin/development')
                ->waitFor('.adm-toc', 10);

            [$heads, $links] = $this->headingsAndLinks($browser);

            $this->assertGreaterThan(5, count($heads), 'the Розробка screen has many sections; if it has not, this test is measuring the wrong page');
            $this->assertSame($heads, $links, 'P-502: the contents must name every heading of the page, in the page order.');

            fwrite(STDERR, "\nP-502: ".count($links)." headings on /admin/development, all of them in the contents\n");
        });
    }

    public function test_a_link_takes_the_reader_to_its_section(): void
    {
        $owner = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($owner) {
            $browser->resize(1440, 900)
                ->loginAs($owner)
                ->visit('/admin/development')
                ->waitFor('.adm-toc', 10);

            $target = $browser->script('return [document.querySelector(".adm-toc [data-toc-link]:last-of-type").getAttribute("data-toc-link")];')[0][0];
            $browser->click('.adm-toc [data-toc-link="'.$target.'"]')->pause(400);

            $top = $browser->script('return [Math.round(document.getElementById('.json_encode($target).').getBoundingClientRect().top)];')[0][0];

            $this->assertLessThan(200, $top, 'P-502: the link did not bring its heading onto the screen.');
            $this->assertGreaterThan(-50, $top, 'P-502: the heading went above the screen - scroll-margin is not holding it under the top bar.');
        });
    }

    public function test_there_is_no_contents_where_there_is_no_room_beside_the_text(): void
    {
        $owner = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($owner) {
            $browser->resize(1100, 900)
                ->loginAs($owner)
                ->visit('/admin/development')
                ->pause(600);

            $shown = $browser->script('const n = document.querySelector(".adm-toc"); return [n ? getComputedStyle(n).display : "absent"];')[0][0];

            $this->assertSame('none', $shown, 'P-502: a contents that covers the text it describes is worse than none.');
        });
    }
}
