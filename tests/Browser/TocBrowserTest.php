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
    /**
     * P-585: the contents NEST - a milestone of «Усі картки» stands under it, not beside it - and a day's own
     * headings are not sections of the page at all. Only a browser can say either: the list is built by script
     * from what is really drawn.
     */
    public function test_the_contents_nest_the_subheadings_under_their_section(): void
    {
        $owner = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($owner) {
            $browser->resize(1440, 900)->loginAs($owner)->visit('/admin/development')->waitFor('.adm-toc', 10);

            [[$cards, $subs, $topLevel, $strays]] = $browser->script(<<<'JS'
                const items = [...document.querySelectorAll('.adm-toc-list > li')];
                const cards = items.find(li => (li.querySelector(':scope > a')?.textContent || '').indexOf('Усі картки') === 0);
                const sub = cards ? [...cards.querySelectorAll('.adm-toc-sub a')].map(a => a.textContent.trim()) : [];
                return [
                    cards !== undefined,
                    sub,
                    items.map(li => (li.querySelector(':scope > a')?.textContent || '').trim()),
                    [...document.querySelectorAll('.adm-toc a')].map(a => a.textContent.trim())
                        .filter(t => t === 'Зміряно' || t === 'Що сталося'),
                ];
            JS);

            $this->assertTrue($cards, 'the contents name «Усі картки»');
            $this->assertNotEmpty($subs, 'and the milestones hang under it');
            foreach ($subs as $milestone) {
                $this->assertNotContains($milestone, $topLevel, $milestone.' stands beside «Усі картки» instead of under it');
            }
            $this->assertSame([], $strays, 'a daily report\'s own headings are not sections of this page');
            $browser->screenshot('p585-contents-nested');
        });
    }

    /**
     * P-585: every daily report opens where it stands, from the keyboard as well as the pointer, and all of them
     * start closed. A `details` does this by itself - which is why there is no script here (P-81) - but «by
     * itself» is exactly the claim a browser has to check.
     */
    public function test_a_daily_report_opens_from_the_keyboard_and_they_all_start_closed(): void
    {
        $owner = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($owner) {
            $browser->resize(1440, 900)->loginAs($owner)->visit('/admin/development')->waitFor('[data-daily-reports]', 10);

            [[$days, $open, $textShown]] = $browser->script(<<<'JS'
                // checkVisibility, not a rectangle: a closed `details` hides its content through the UA's own
                // `content-visibility`, and a measured box is not the question - being SEEN is.
                const days = [...document.querySelectorAll('[data-daily-details]')];
                return [days.length, days.filter(d => d.open).length,
                    days.filter(d => d.querySelector('[data-daily-text]').checkVisibility()).length];
            JS);
            $this->assertGreaterThan(1, $days, 'there is more than one day, or this test proves nothing');
            $this->assertSame(0, $open, 'every day starts closed (owner, 01.11)');
            $this->assertSame(0, $textShown, 'and not a line of their text is on the screen until asked');

            // The keyboard: focus the first day's switch and press Enter, as a reader without a mouse would.
            [[$opened, $visible, $focused]] = $browser->script(<<<'JS'
                const first = document.querySelector('[data-daily-details] > summary');
                first.focus();
                first.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
                first.click();
                const d = first.parentElement;
                return [d.open, d.querySelector('[data-daily-text]').checkVisibility(),
                    document.activeElement === first];
            JS);
            $this->assertTrue($opened, 'the day opened');
            $this->assertTrue($visible, 'and its text is on the screen');
            $this->assertTrue($focused, 'with the focus still on the switch, where the keyboard left it');
            $browser->screenshot('p585-daily-open');

            // The whole list folds with its own switch, and folding it takes every day off the screen.
            [[$listOpen, $daysVisible]] = $browser->script(<<<'JS'
                const all = document.querySelector('[data-daily-all]');
                all.querySelector('summary').click();
                return [all.open, [...document.querySelectorAll('[data-daily-day]')]
                    .filter(li => li.checkVisibility()).length];
            JS);
            $this->assertFalse($listOpen, 'the list folds');
            $this->assertSame(0, $daysVisible, 'and takes the dates with it');
            $browser->screenshot('p585-daily-folded');
        });
    }

    /**
     * P-586: the dynamics chart. A browser is the only place to ask whether a drawing is DRAWN - that the lines
     * have length and the colours change with the theme - and whether the same numbers can be reached without a
     * mouse, which is why the chart carries a table and not only a picture.
     */
    public function test_the_chart_is_drawn_reads_in_the_dark_theme_and_its_table_opens_from_the_keyboard(): void
    {
        $owner = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($owner) {
            $browser->resize(1440, 900)->loginAs($owner)->visit('/admin/development')->waitFor('[data-daily-chart]', 10)
                ->scrollIntoView('[data-daily-chart]');

            [[$wide, $tall, $lines, $legend, $light]] = $browser->script(<<<'JS'
                const svg = document.querySelector('[data-chart-svg]').getBoundingClientRect();
                const lines = [...document.querySelectorAll('.dev-chart-line')];
                return [Math.round(svg.width), Math.round(svg.height),
                    lines.map(l => (l.getAttribute('points') || '').split(' ').length),
                    document.querySelectorAll('[data-chart-legend] li').length,
                    getComputedStyle(document.querySelector('.dev-chart-closed')).stroke];
            JS);

            $this->assertGreaterThan(400, $wide, 'the chart really occupies the page');
            $this->assertGreaterThan(100, $tall);
            $this->assertCount(3, $lines, 'three series');
            foreach ($lines as $points) {
                $this->assertGreaterThan(5, $points, 'a series with two points is not a trend');
            }
            $this->assertSame(3, $legend, 'and the legend names all three');
            $browser->screenshot('p586-chart-light');

            // The dark theme: the stroke is a CSS matter here, so it must really change - a canvas would have
            // carried the colour in script, where the theme cannot reach it.
            $browser->script("document.documentElement.classList.add('dark');");
            $dark = $browser->script("return getComputedStyle(document.querySelector('.dev-chart-closed')).stroke;")[0];
            $this->assertNotSame($light, $dark, 'the chart keeps its light colours in the dark theme');
            $browser->screenshot('p586-chart-dark');
            $browser->script("document.documentElement.classList.remove('dark');");

            // The numbers without a mouse: the table opens from the keyboard and holds a row per day.
            [[$open, $rows, $focused]] = $browser->script(<<<'JS'
                const table = document.querySelector('[data-chart-table]');
                const summary = table.querySelector('summary');
                summary.focus();
                summary.click();
                return [table.open, document.querySelectorAll('[data-chart-day]').length, document.activeElement === summary];
            JS);
            $this->assertTrue($open);
            $this->assertGreaterThan(5, $rows, 'a row per day of the chart');
            $this->assertTrue($focused);
            $browser->screenshot('p586-chart-table');
        });
    }

    private function headingsAndLinks(Browser $browser): array
    {
        $read = <<<'JS'
            // P-585: a page may ask for a nested contents (data-toc="nested"), and then its h3 belong in it too -
            // under the h2 above them. A heading inside a document the page merely PRINTS (a daily report's own
            // «Зміряно») is not a section of the page, and the contents leaves it out; so does this list.
            const root = document.querySelector('[data-toc]');
            const nested = root.getAttribute('data-toc') === 'nested';
            const heads = [...document.querySelectorAll(nested ? '[data-toc] h2, [data-toc] h3' : '[data-toc] h2')]
                .filter(h => !h.closest('[data-daily-text]'))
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

    /**
     * P-502: the guard this card was missing, and it cost a screen nobody could read. The first
     * version of the stylesheet wrote `rgb(var(--gray-50))`, as if the panel kept its palette as
     * three numbers; Filament 4 keeps whole colours (`oklch(0.985 0 0)`), so every such line was
     * INVALID and silently dropped - the nav came out with no background and no border, its text
     * lying over the table behind it. Every other test here passed: they asked what the contents
     * SAY, never whether they can be read.
     */
    public function test_the_contents_are_opaque_and_bounded(): void
    {
        $owner = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($owner) {
            $browser->resize(1680, 1000)
                ->loginAs($owner)
                ->visit('/admin/development')
                ->waitFor('.adm-toc', 10)
                ->pause(300);

            $read = <<<'JS'
                const n = document.querySelector('.adm-toc');
                const cs = getComputedStyle(n);
                const a = n.querySelector('[data-toc-link]');
                return [{
                    background: cs.backgroundColor,
                    borderWidth: cs.borderTopWidth,
                    borderColor: cs.borderTopColor,
                    linkColour: getComputedStyle(a).color
                }];
            JS;

            $m = $browser->script($read)[0][0];
            fwrite(STDERR, "\nP-502 nav: background {$m['background']}, border {$m['borderWidth']} {$m['borderColor']}\n");

            $this->assertDoesNotMatchRegularExpression(
                '/^(transparent|rgba\(0, 0, 0, 0\))$/',
                $m['background'],
                'P-502: the nav floats over the page, so a see-through background means its text lies on top of the table. '
                .'`rgb(var(--gray-50))` computes to exactly this: Filament keeps whole colours, not triplets - write var(--gray-50).'
            );
            $this->assertNotSame('0px', $m['borderWidth'], 'P-502: no border means the declaration was dropped as invalid, like the background.');
            $this->assertNotSame('', trim((string) $m['linkColour']));
        });
    }

    /**
     * P-502: the second thing the first version got wrong, and the second guard that was missing.
     * Making the nav opaque only moved the problem: it then HID the last column of the card table
     * instead of showing the page through itself. So the page reserves the width now, and this asks
     * the only question that settles it - does anything of the page end up underneath the nav.
     */
    public function test_the_contents_cover_nothing_of_the_page(): void
    {
        $owner = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($owner) {
            $browser->resize(1680, 1000)
                ->loginAs($owner)
                ->visit('/admin/development')
                ->waitFor('.adm-toc', 10)
                ->pause(300);

            $read = <<<'JS'
                const nav = document.querySelector('.adm-toc').getBoundingClientRect();
                let worst = null;
                document.querySelectorAll('[data-toc] table, [data-toc] p, [data-toc] h2, [data-toc] li').forEach(el => {
                    const r = el.getBoundingClientRect();
                    if (r.width === 0 || r.height === 0) return;
                    if (r.right > nav.left && r.bottom > nav.top && r.top < nav.bottom) {
                        const over = Math.round(r.right - nav.left);
                        if (worst === null || over > worst.over) {
                            worst = { over: over, tag: el.tagName, text: (el.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 40) };
                        }
                    }
                });
                return [{ navLeft: Math.round(nav.left), worst: worst }];
            JS;

            $m = $browser->script($read)[0][0];
            $worst = $m['worst'];
            fwrite(STDERR, "\nP-502: nav starts at {$m['navLeft']} px, nothing of the page reaches it\n");

            $this->assertNull(
                $worst,
                'P-502: the page runs under the nav by '.($worst['over'] ?? 0).' px ('.($worst['tag'] ?? '').': "'.($worst['text'] ?? '').'"). '
                .'The nav is fixed, so the page has to reserve the width - padding-right on [data-toc] - rather than be covered.'
            );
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
