<?php

namespace Tests\Browser;

use Facebook\WebDriver\WebDriverKeys;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-633 (the owner's design of 07.11): the catalogue in the header - «Каталог» opens the whole of it, a top
 * section with sub-sections opens its own, what does not fit stands under «Ще», and a section without
 * sub-sections is a plain link with no sign at all.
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
            catalogueShown: shown(document.querySelector('.nav-drop--catalog .nav-panel')),
            catalogueLinks: document.querySelectorAll('.nav-drop--catalog .nav-panel a').length,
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
            $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('.nav-drop--catalog');

            $read = fn () => $browser->script(self::SEEN)[0][0];

            $shut = $read();
            fwrite(STDERR, "\nP-633 closed: ".json_encode($shut, JSON_UNESCAPED_UNICODE)."\n");
            $this->assertSame(0, $shut['shownPanels'], 'nothing is open before anything is pressed');
            $this->assertSame(0, $shut['linksInSummaries'], 'a name is a link BESIDE the sign, never inside the summary (P-600)');
            $this->assertSame(['Туристичне', 'Альпінізм'], $shut['branchNames'], 'the two roots that have sub-sections carry a sign');
            $this->assertSame(['Меблі', 'Гірськолижне'], $shut['plainNames'], 'a root without sub-sections is a plain link, and the PAGES are no longer in this row (the owner, 07.11)');
            $this->assertTrue($shut['more'], 'the fifth root fell to «Ще»');
            $this->assertSame(['Поза баром'], $shut['moreLinks']);

            // The pointer alone opens it: that is the rule which overrides the browser's own sheet.
            $browser->mouseover('.nav-drop--catalog > summary');
            $browser->pause(150);
            $this->assertTrue($read()['catalogueShown'], 'the pointer opens the catalogue');
            // Away from it - the brand, which is on the page at every width this test uses.
            $browser->mouseover('.brand');
            $browser->pause(150);
            $this->assertFalse($read()['catalogueShown'], 'and leaving it closes it again');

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

            // A press opens it and keeps it open, with every section and sub-section inside.
            $browser->click('.nav-drop--catalog > summary');
            $opened = $read();
            $browser->screenshot('p633-catalogue-panel-1600');
            $this->assertTrue($opened['catalogueShown']);
            $this->assertSame(1, $opened['open'], 'one panel open');
            $this->assertSame(8, $opened['catalogueLinks'], 'five sections and the three sub-sections under them');

            // The panel hangs from the left edge of its own trigger. A closed one has no box at all
            // (`content-visibility`), so only the open one is measured - here «Каталог».
            $this->assertCount(1, $opened['edges']);
            $this->assertLessThanOrEqual(1, abs($opened['edges'][0]['panel'] - $opened['edges'][0]['trigger']), 'the catalogue panel opens under its button');

            // A second trigger closes the first: one panel at a time is the script's whole job here.
            $browser->click('#v3-nav .nav-branch:first-child .nav-drop > summary');
            $second = $read();
            fwrite(STDERR, 'P-633 after the second press: '.json_encode($second, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $this->assertSame(1, $second['open'], 'the first panel closed when the second opened');
            $this->assertFalse($second['catalogueShown']);
            // And a SECTION's panel under the section's NAME, which is the whole of the owner's note: the
            // `<details>` wraps only the chevron, so without this the panel slid to the right of the name.
            $this->assertCount(1, $second['edges']);
            $this->assertLessThanOrEqual(1, abs($second['edges'][0]['panel'] - $second['edges'][0]['trigger']), 'a section opens under its name, not beside the sign');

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

    public function test_on_a_phone_the_navigation_is_behind_the_button_and_nothing_opens_on_hover(): void
    {
        $this->catalogue();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 390, 844);
            $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('.menu-toggle');

            [$phone] = $browser->script(<<<'JS'
                const shown = el => !!el && el.checkVisibility({checkVisibilityCSS: true, contentVisibilityAuto: true});
                return [{
                    toggle: shown(document.querySelector('.menu-toggle')),
                    nav: shown(document.querySelector('#v3-nav')),
                    hoverRuleApplies: window.matchMedia('(min-width: 901px)').matches,
                }];
            JS)[0];
            fwrite(STDERR, "\nP-633 phone: ".json_encode($phone)."\n");
            $browser->screenshot('p633-catalogue-390');

            $this->assertTrue($phone['toggle'], 'the button is the way into the menu on a phone');
            $this->assertFalse($phone['nav'], 'and the navigation is folded behind it');
            $this->assertFalse($phone['hoverRuleApplies'], 'the hover rule does not reach this width');
        });
    }
}
