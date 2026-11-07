<?php

namespace Tests\Browser;

use Facebook\WebDriver\WebDriverKeys;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-633 (the owner's design of 07.11, as rounds four and five left it): the catalogue in the header is the
 * ROW of top sections - one with sub-sections opens its own panel, what does not fit stands under «Ще», and
 * one without them is a plain link with no sign at all. There is no «Каталог» button and no «Меню» button:
 * on a desktop the row says it already, and on a phone the row is gone and the page's own «▶ Каталог»
 * accordion is the way in.
 *
 * Every claim here needs a browser and none of them can be read off the markup. The panels are the bodies
 * of `<details>`, which the browser hides and shows by its own sheet; whether one is SEEN depends on the
 * cascade (the hover rule overriding that sheet), and whether only one is open at a time, whether Escape
 * closes it and gives the focus back, and whether a press elsewhere closes it, depend on the script.
 */
class CatalogueNavTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function catalogue(): void
    {
        // Five roots: four fill the bar, the fifth falls to «Ще». Two of them have sub-sections.
        foreach ([['nav-tourist', 'Туристичне', 2], ['nav-climb', 'Альпінізм', 1], ['nav-furniture', 'Меблі', 0], ['nav-ski', 'Гірськолижне', 0], ['nav-extra', 'Поза баром', 0]] as $i => [$slug, $name, $children]) {
            $root = $this->category($slug, uk: $name);
            $root->update(['tree_order' => $i + 1]);
            foreach (range(1, max($children, 0)) as $n) {
                if ($children === 0) {
                    break;
                }
                $child = $this->category($slug.'-'.$n, uk: $name.' — розділ '.$n);
                $child->update(['parent_id' => $root->id, 'tree_order' => $n]);
            }
        }
    }

    private const SEEN = <<<'JS'
        // `display` lies about a closed `<details>`: Chrome hides its body with `content-visibility`, and
        // the property still computes to `block`. `checkVisibility` answers about what is DRAWN.
        const shown = el => !!el && el.checkVisibility({checkVisibilityCSS: true, contentVisibilityAuto: true});
        const drops = [...document.querySelectorAll('[data-nav-drop]')];
        return [{
            drops: drops.length,
            open: drops.filter(d => d.open).length,
            shownPanels: drops.filter(d => shown(d.querySelector('.nav-panel'))).length,
            // P-633 rounds four and five: the coral «Каталог» button and the «Меню» button are gone from
            // the markup at every width, so here the claim is PRESENCE, not whether they are drawn - a
            // button hidden by a width would come back with the next stylesheet.
            catalogueButton: !!document.querySelector('.nav-drop--catalog, .catalog-button'),
            menuToggle: !!document.querySelector('.menu-toggle'),
            more: !!document.querySelector('.nav-drop--more'),
            moreLinks: [...document.querySelectorAll('.nav-drop--more .nav-panel a')].map(a => a.textContent.trim()),
            // A root WITH sub-sections: the name is a link beside the sign, never inside the summary (P-600).
            branchNames: [...document.querySelectorAll('#v3-nav .nav-branch > a')].map(a => a.textContent.trim()),
            linksInSummaries: document.querySelectorAll('#v3-nav summary a').length,
            // A root WITHOUT them is a plain link in the navigation, with no sign of its own.
            plainNames: [...document.querySelectorAll('#v3-nav > a')].map(a => a.textContent.trim()),
            // P-633 (the owner, 07.11): the panel opens under the NAME of its section, not under the sign
            // beside it. The left edge of the two is the measurement; the pages are gone from this row.
            edges: [...document.querySelectorAll('[data-nav-drop]')].filter(d => d.open).map(d => {
                const trigger = d.closest('.nav-branch') || d;
                const panel = d.querySelector('.nav-panel');
                return {trigger: Math.round(trigger.getBoundingClientRect().left), panel: panel ? Math.round(panel.getBoundingClientRect().left) : null};
            }),
            active: document.activeElement.tagName.toLowerCase() + '.' + (document.activeElement.className || ''),
        }];
    JS;

    public function test_the_catalogue_opens_from_the_header_and_only_one_panel_is_open_at_a_time(): void
    {
        $this->catalogue();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 950);
            $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('#v3-nav .nav-branch');

            $read = fn () => $browser->script(self::SEEN)[0][0];

            $shut = $read();
            fwrite(STDERR, "\nP-633 closed: ".json_encode($shut, JSON_UNESCAPED_UNICODE)."\n");
            $this->assertSame(0, $shut['shownPanels'], 'nothing is open before anything is pressed');
            $this->assertSame(0, $shut['linksInSummaries'], 'a name is a link BESIDE the sign, never inside the summary (P-600)');
            $this->assertSame(['Туристичне', 'Альпінізм'], $shut['branchNames'], 'the two roots that have sub-sections carry a sign');
            $this->assertSame(['Меблі', 'Гірськолижне'], $shut['plainNames'], 'a root without sub-sections is a plain link, and the PAGES are no longer in this row (the owner, 07.11)');
            $this->assertTrue($shut['more'], 'the fifth root fell to «Ще»');
            $this->assertSame(['Поза баром'], $shut['moreLinks']);

            $this->assertFalse($shut['catalogueButton'], 'the «Каталог» button is gone from the markup: the row beside it is the catalogue (the owner, round four)');
            $this->assertFalse($shut['menuToggle'], 'and so is the «Меню» button, which only ever folded that row (the owner, round five)');

            // P-633 (the owner, round three): resting on the NAME of a section opens it - not only on the
            // little sign - and walking from there into the panel does not lose it. Both were one fault:
            // the pointer answered on the `<details>`, which wraps the sign alone, so the name did nothing
            // and the walk down crossed bare page and shut the menu before the hand arrived.
            $browser->mouseover('#v3-nav .nav-branch:first-child > a');
            $browser->pause(150);
            $byName = $read();
            fwrite(STDERR, 'P-633 pointer on the NAME: '.json_encode($byName, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $this->assertSame(1, $byName['open'], 'resting on the name of a section opens its panel');

            $browser->mouseover('#v3-nav .nav-branch:first-child .nav-panel a:last-child');
            $browser->pause(250);
            $this->assertSame(1, $read()['open'], 'and walking into the panel keeps it open');

            $browser->mouseover('.brand');
            $browser->pause(400);
            $this->assertSame(0, $read()['open'], 'leaving the whole of it closes it');

            // A press opens a section and keeps it open.
            $browser->click('#v3-nav .nav-branch:first-child .nav-drop > summary');
            $opened = $read();
            $browser->screenshot('p633-catalogue-panel-1600');
            $this->assertSame(1, $opened['open'], 'one panel open');

            // The panel hangs from the left edge of its own trigger. A closed one has no box at all
            // (`content-visibility`), so only the open one is measured.
            $this->assertCount(1, $opened['edges']);
            $this->assertLessThanOrEqual(1, abs($opened['edges'][0]['panel'] - $opened['edges'][0]['trigger']), 'a section opens under its name, not beside the sign');

            // A second trigger closes the first: one panel at a time is the script's whole job here.
            $browser->click('.nav-drop--more > summary');
            $second = $read();
            fwrite(STDERR, 'P-633 after the second press: '.json_encode($second, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $this->assertSame(1, $second['open'], 'the first panel closed when the second opened');
            $this->assertCount(1, $second['edges']);
            $this->assertLessThanOrEqual(1, abs($second['edges'][0]['panel'] - $second['edges'][0]['trigger']), '«Ще» opens under itself too');

            // Escape closes the open one and gives the focus back to the sign that opened it.
            $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::ESCAPE);
            $afterEscape = $read();
            $this->assertSame(0, $afterEscape['open'], 'Escape closes it');
            $this->assertStringStartsWith('summary', $afterEscape['active'], 'and the focus is back on the sign');

            // A press anywhere else closes it too.
            $browser->click('#v3-nav .nav-branch:first-child .nav-drop > summary');
            $this->assertSame(1, $read()['open']);
            // Somewhere a panel cannot cover and that is not itself a link: the terms at the top of the
            // header. Pressing the heading of the page failed here - the open panel was over it.
            $browser->click('.utility > span:first-child');
            $this->assertSame(0, $read()['open'], 'a press outside closes the menu');
        });
    }

    public function test_on_a_phone_the_header_has_no_way_in_and_the_page_carries_the_catalogue_itself(): void
    {
        $this->catalogue();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 390, 844);
            $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('.brand');

            [$phone] = $browser->script(<<<'JS'
                const shown = el => !!el && el.checkVisibility({checkVisibilityCSS: true, contentVisibilityAuto: true});
                const row = document.querySelector('.navigation');
                return [{
                    toggle: !!document.querySelector('.menu-toggle'),
                    catalogueButton: !!document.querySelector('.nav-drop--catalog, .catalog-button'),
                    nav: shown(document.querySelector('#v3-nav')),
                    // The owner asked for no empty place where the two buttons were: the row that held them
                    // holds nothing else on a phone, so it is not drawn at all. Its height is the proof.
                    rowShown: shown(row),
                    rowHeight: row ? Math.round(row.getBoundingClientRect().height) : null,
                    // What the header still has to be on a phone.
                    brand: shown(document.querySelector('.brand')),
                    search: shown(document.querySelector('.search input')),
                    hoverRuleApplies: window.matchMedia('(min-width: 901px)').matches,
                }];
            JS)[0];
            fwrite(STDERR, "\nP-633 phone home: ".json_encode($phone)."\n");
            $browser->screenshot('p633-catalogue-390');

            $this->assertFalse($phone['toggle'], 'the «Меню» button is gone (the owner, round five)');
            $this->assertFalse($phone['catalogueButton'], 'and so is the coral «Каталог» button');
            $this->assertFalse($phone['nav'], 'the row of sections is not drawn on a phone');
            $this->assertFalse($phone['rowShown'], 'and the row that held the two buttons is not drawn either');
            $this->assertSame(0, $phone['rowHeight'], 'so it leaves no empty place behind');
            $this->assertTrue($phone['brand'], 'the rest of the header is untouched');
            $this->assertTrue($phone['search'], 'and the search is still there');
            $this->assertFalse($phone['hoverRuleApplies'], 'the hover rule does not reach this width');

            // And this is where a phone DOES reach the catalogue: the page's own accordion, served closed
            // on a phone by `category-nav.js` and opened by a press, with no script of the header involved.
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/nav-tourist/')->assertPresent('.ct-catalog');

            [$inner] = $browser->script(<<<'JS'
                const shown = el => !!el && el.checkVisibility({checkVisibilityCSS: true, contentVisibilityAuto: true});
                const box = document.querySelector('.ct-catalog');
                return [{
                    accordion: shown(box),
                    open: !!box && box.open,
                    links: shown(box && box.querySelector('nav')),
                    toggle: !!document.querySelector('.menu-toggle'),
                    catalogueButton: !!document.querySelector('.nav-drop--catalog, .catalog-button'),
                }];
            JS)[0];
            fwrite(STDERR, 'P-633 phone category: '.json_encode($inner).PHP_EOL);

            $this->assertTrue($inner['accordion'], 'the «Каталог» accordion of the page is there on a phone');
            $this->assertFalse($inner['open'], 'and it starts folded, as a phone wants it');
            $this->assertFalse($inner['links'], 'so the tree is not on the screen before it is asked for');
            $this->assertFalse($inner['toggle'], 'the header of an inner page has no «Меню» button either');
            $this->assertFalse($inner['catalogueButton'], 'and no «Каталог» button');

            $browser->click('.ct-catalog > summary');
            $browser->pause(150);

            [$opened] = $browser->script(<<<'JS'
                const shown = el => !!el && el.checkVisibility({checkVisibilityCSS: true, contentVisibilityAuto: true});
                const box = document.querySelector('.ct-catalog');
                return [{
                    open: box.open,
                    names: [...box.querySelectorAll('nav a')].filter(shown).map(a => a.textContent.trim()),
                }];
            JS)[0];
            fwrite(STDERR, 'P-633 phone category opened: '.json_encode($opened, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p633-catalogue-390-accordion');

            $this->assertTrue($opened['open'], 'a press opens it');
            $this->assertContains('Туристичне', $opened['names'], 'and the catalogue is on the screen, reached with no header button at all');
        });
    }
}
