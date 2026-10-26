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
