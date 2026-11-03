<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueCategory;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-598: on a phone the catalogue is the accordion the live site has - «Каталог» is a button that hides and shows the
 * sections, the sections are green rows with «+» at the right, and one root is open at a time.
 *
 * The markup was already `<details>` (P-451) and the first pass of this card folded the roots; the owner looked at it
 * on 02.11 and named what was still missing - the button, the green and the one-at-a-time. All three are attributes or
 * colours no stylesheet can set alone, so the proof is a real Chrome at 375 px, not a reading of the sheet.
 *
 * Third pass, same day: and NO FLASH. The owner saw the whole open catalogue drawn and then folded away on every
 * fresh load, because the folding was the deferred script's work. The last test here is the guard on that, and it
 * proves it the only way a browser can: it blocks the script's own file and looks at the page that is left, which is
 * the page of the first frame.
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/favourites/` - one that still
 * wears it, needs no fixture and is not rate-limited (the sign-in page is, and twenty guards knocking
 * on it turned the browser suite red with 429s). The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
 */
class MobileCatalogueTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The repair is the root production keeps APART, at the bottom of the block (its slug is named in
        // config('sites.prokat.menu.apart'), P-451) - on a phone it is one more row of the same strip, with no opener.
        foreach ([['p598-tur', 'Прокат туристичного спорядження', ['намети', 'спальники']], ['p598-mebli', 'Прокат меблів', ['столи']], ['remont-turisticheskogo-snaryazheniya', 'Ремонт спорядження', []]] as [$slug, $name, $children]) {
            $root = $this->category($slug, uk: $name);
            foreach ($children as $i => $child) {
                $kid = $this->category($slug.'-'.$i, uk: $child);
                CatalogueCategory::whereKey($kid->id)->update(['parent_id' => $root->id]);
            }
        }
    }

    private const READ = <<<'JS'
        const nav = document.querySelector('.side__catalogue');
        const fold = nav.querySelector('.side__fold');
        const title = nav.querySelector('.side__title');
        const roots = [].map.call(nav.querySelectorAll('#side-catalogue-sections > li'), li => {
            const details = li.querySelector(':scope > details');
            const sub = li.querySelector(':scope > details > ul');
            const link = li.querySelector(':scope > a') || li.querySelector('a');
            const sign = details ? getComputedStyle(details.querySelector(':scope > summary.side__toggle'), '::before') : null;
            return {
                name: link.textContent.trim(),
                foldable: !!details,
                open: details ? details.open : null,
                subSeen: sub ? sub.checkVisibility() : false,
                sign: sign ? sign.content : null,
                colour: getComputedStyle(link).color,
                rowHeight: link.getBoundingClientRect().height,
            };
        });
        const apart = [].map.call(nav.querySelectorAll('#side-catalogue-apart > li'), li => ({
            name: li.querySelector('a').textContent.trim(),
            foldable: !!li.querySelector('details'),
            colour: getComputedStyle(li.querySelector('a')).color,
            rowHeight: li.querySelector('a').getBoundingClientRect().height,
        }));
        return [{
            roots,
            apart,
            subsOnScreen: [].filter.call(nav.querySelectorAll('#side-catalogue-sections > li > details > ul'), u => u.checkVisibility()).length,
            listsOnScreen: [].filter.call(nav.querySelectorAll(':scope > ul'), u => u.checkVisibility()).length,
            lists: nav.querySelectorAll(':scope > ul').length,
            fold: {
                hidden: fold.hidden,
                seen: fold.checkVisibility(),
                expanded: fold.getAttribute('aria-expanded'),
                words: fold.textContent.trim(),
                controls: fold.getAttribute('aria-controls'),
                hamburger: getComputedStyle(fold, '::before').maskImage || getComputedStyle(fold, '::before').webkitMaskImage,
                height: fold.getBoundingClientRect().height,
                colour: getComputedStyle(fold).color,
            },
            titleSeen: title.checkVisibility(),
            background: getComputedStyle(nav).backgroundColor,
        }];
    JS;

    /** The green of the catalogue bar, which is production's own #3F8237 (themes/green1/theme.css). */
    private const GREEN = 'rgb(63, 130, 55)';

    public function test_on_a_phone_the_sections_stand_behind_the_catalogue_button(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 700);
            $browser->visit($this->origin().'/favourites/')->pause(400)->scrollIntoView('.side__catalogue');

            $folded = $browser->driver->executeScript(self::READ)[0];

            // The button is there, it is the title of the block on a phone, and it says the sections are away.
            $this->assertFalse($folded['fold']['hidden'], 'the `hidden` attribute is back on the button: that is the flash of the second pass');
            $this->assertTrue($folded['fold']['seen']);
            $this->assertSame('Каталог', $folded['fold']['words']);
            $this->assertSame('false', $folded['fold']['expanded']);
            $this->assertStringContainsString('svg', (string) $folded['fold']['hamburger'], 'no hamburger beside the word');
            $this->assertSame('rgb(255, 255, 255)', $folded['fold']['colour']);
            $this->assertGreaterThanOrEqual(44, $folded['fold']['height'], 'the bar is a row to tap');
            $this->assertFalse($folded['titleSeen'], 'the yellow title stands above the button: production has one bar there, not two');
            $this->assertSame(self::GREEN, $folded['background'], 'the block is not the green of the live site');

            // And nothing of the catalogue is on the screen until it is asked for, as production starts it.
            $this->assertSame(2, $folded['lists']);
            $this->assertSame(0, $folded['listsOnScreen'], 'the sections are dumped under the content before the button is pressed');
            $browser->screenshot('p598-phone-button-folded');

            // One tap: the sections come, every root folded, «+» on those that have children and nothing on the leaf.
            $browser->click('.side__fold')->pause(300);
            $open = $browser->driver->executeScript(self::READ)[0];

            $this->assertSame('true', $open['fold']['expanded']);
            $this->assertSame(2, $open['listsOnScreen'], 'the repair stands apart in the data and is one more row on the screen');
            $this->assertCount(2, $open['roots']);
            $this->assertSame(0, $open['subsOnScreen'], 'the sections arrive folded, not with a tree under the first of them');
            foreach (array_merge($open['roots'], $open['apart']) as $root) {
                $this->assertSame('rgb(255, 255, 255)', $root['colour'], $root['name'].' is not white on the green');
                $this->assertGreaterThanOrEqual(44, $root['rowHeight'], $root['name'].' is a row too short to tap');
            }
            $this->assertSame('"+"', (string) $open['roots'][0]['sign'], 'a foldable root says «+», as the live site does');
            $this->assertSame(['Ремонт спорядження'], array_column($open['apart'], 'name'));
            $this->assertFalse($open['apart'][0]['foldable'], 'the row of the repair is a plain row, with no sign - as on the live site');
            $browser->screenshot('p598-phone-button-open');

            // And the same tap puts them away again: it is a toggle, as production's is.
            $browser->click('.side__fold')->pause(300);
            $again = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('false', $again['fold']['expanded']);
            $this->assertSame(0, $again['listsOnScreen']);
        });
    }

    public function test_on_a_phone_one_root_is_open_at_a_time(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 700);
            $browser->visit($this->origin().'/favourites/')->pause(400)
                ->scrollIntoView('.side__catalogue')->click('.side__fold')->pause(300);

            $first = '#side-catalogue-sections > li:nth-child(1) > details > summary.side__toggle';
            $second = '#side-catalogue-sections > li:nth-child(2) > details > summary.side__toggle';

            $browser->scrollIntoView($first)->click($first)->pause(300);
            $one = $browser->driver->executeScript(self::READ)[0];
            $this->assertTrue((bool) $one['roots'][0]['open']);
            $this->assertSame('"−"', (string) $one['roots'][0]['sign'], 'an open root says «−»');
            $this->assertSame(1, $one['subsOnScreen']);
            $browser->screenshot('p598-phone-one-open');

            // The second one: the first folds itself, which is what the owner asked for after the first pass.
            $browser->scrollIntoView($second)->click($second)->pause(300);
            $two = $browser->driver->executeScript(self::READ)[0];
            $this->assertTrue((bool) $two['roots'][1]['open']);
            $this->assertFalse((bool) $two['roots'][0]['open'], 'two roots stayed open: an accordion, not a tree');
            $this->assertSame('"+"', (string) $two['roots'][0]['sign'], 'and the sign of the one that folded went back to «+»');
            $this->assertSame(1, $two['subsOnScreen'], 'one list of sub-sections on the screen, not two');
            $browser->screenshot('p598-phone-second-open');
        });
    }

    /**
     * The case the owner photographed first: standing INSIDE a root, where the server opens that branch on purpose
     * (P-451) - right beside the content on a wide screen, and the whole first screen of the block on a phone.
     */
    public function test_the_branch_the_visitor_stands_in_is_folded_on_a_phone_and_open_on_a_wide_screen(): void
    {
        $this->browse(function (Browser $browser) {
            // The wide screen first: nothing of P-451 or P-582 may move there.
            $this->viewport($browser, 1280, 900);
            $browser->visit($this->origin().'/favourites/')->pause(400);
            $wide = $browser->driver->executeScript(self::READ)[0];
            // P-620: «the branch the visitor stands in» can only be seen on a CATEGORY page, and those wear
            // the owner's SOLAR theme now, whose side catalogue is `.ct-catalog` and has none of the things
            // this file measures (the fold button, the sign, the green of P-451/P-582). That the solar one
            // opens the branch and marks it is asked by `StorefrontMenuTest` on a category; what is asked
            // HERE is the column of the storefront, on a page that still has one.
            $this->assertSame(0, $wide['subsOnScreen'], 'no branch is current off a category page');
            $this->assertSame('"▸"', (string) $wide['roots'][1]['sign'], 'and the sign is the one P-451 drew');
            // Not the `hidden` attribute any more (third pass): the sheet keeps the button off the wide screen, which
            // is why it never blinks there either. What is asked is therefore whether it is SEEN, not what it carries.
            $this->assertFalse($wide['fold']['seen'], 'the phone button is on a wide screen, where there is nothing to fold');
            $this->assertTrue($wide['titleSeen'], 'and the title of the block is its own again');
            $this->assertSame(2, $wide['listsOnScreen'], 'the column shows what it always showed');
            $this->assertSame('rgba(0, 0, 0, 0)', $wide['background'], 'the green is the phone\'s, not the column\'s');
            $browser->screenshot('p598-branch-wide');

            // The same page on a phone: behind the button, and folded under it.
            $this->viewport($browser, 375, 700);
            $browser->visit($this->origin().'/favourites/')->pause(400)
                ->scrollIntoView('.side__catalogue');
            $arrived = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame(0, $arrived['listsOnScreen'], 'no list is dumped under the content');

            $browser->click('.side__fold')->pause(300);
            $narrow = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame(0, $narrow['subsOnScreen'], 'no branch is open on a phone either');
            foreach ($narrow['roots'] as $root) {
                $this->assertFalse((bool) $root['open'], $root['name'].' is open on a phone');
            }
            $this->assertSame('"+"', (string) $narrow['roots'][0]['sign']);
            $browser->screenshot('p598-branch-phone');
        });
    }

    /** The keyboard reaches the button and the state it announces is the state of the sections. */
    public function test_the_button_is_reached_by_the_keyboard_and_says_what_it_did(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 700);
            $browser->visit($this->origin().'/favourites/')->pause(400)->scrollIntoView('.side__catalogue');

            [$before] = $browser->script('document.querySelector(".side__fold").focus(); return [document.activeElement === document.querySelector(".side__fold"), getComputedStyle(document.querySelector(".side__fold")).outlineColor];');
            $this->assertTrue($before[0], 'the button cannot be focused');

            $browser->keys('.side__fold', '{enter}')->pause(300);
            $after = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('true', $after['fold']['expanded'], 'Enter did not open the sections');
            $this->assertSame(2, $after['listsOnScreen']);
            $this->assertSame($after['fold']['controls'], 'side-catalogue-sections side-catalogue-apart', 'what it announces belongs to the lists it names');
        });
    }

    /** A CDP command, the way `viewport()` sends one: the browser's own protocol, through the WebDriver session. */
    private function cdp(Browser $browser, string $command, array $params = []): void
    {
        $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
            'cmd' => $command,
            'params' => $params === [] ? (object) [] : $params,
        ]);
    }

    /**
     * The flash, and why it is measured like this.
     *
     * `side-catalogue.js` is `defer`: it runs after the document is parsed, which is after the first paint. So
     * whatever the page looks like WITHOUT it is what the visitor sees for that moment - and until the third pass
     * that was the whole catalogue, open, which the script then folded away. The file is blocked here and the page
     * read as it stands: that is the first frame, held still.
     *
     * Blocking it rather than turning scripting off is the point: with scripting off a browser would also render
     * `<noscript>`, and the question here is what the page looks like while the script is still COMING.
     */
    public function test_there_is_no_flash_the_page_is_already_folded_before_its_script_runs(): void
    {
        $this->browse(function (Browser $browser) {
            $this->cdp($browser, 'Network.enable');
            $this->cdp($browser, 'Network.setBlockedURLs', ['urls' => ['*side-catalogue.js*']]);

            try {
                $this->viewport($browser, 375, 700);
                $browser->visit($this->origin().'/favourites/')->pause(400)->scrollIntoView('.side__catalogue');
                $phone = $browser->driver->executeScript(self::READ)[0];

                $this->assertSame(0, $phone['listsOnScreen'], 'with no script the sections are on the screen - that is the flash, drawn and then taken away');
                $this->assertTrue($phone['fold']['seen'], 'and the button that folds them is not even there yet');
                $this->assertFalse($phone['titleSeen'], 'the yellow title would be swapped for the button a moment later: another flash');
                $browser->screenshot('p598-phone-first-frame');

                // The same page on a wide screen, where there is nothing to fold: the column stands from the first
                // frame too, and the button is not in it. Hiding BOTH ways is the sheet's, so neither can blink.
                $this->viewport($browser, 1280, 900);
                $browser->visit($this->origin().'/favourites/')->pause(400);
                $wide = $browser->driver->executeScript(self::READ)[0];

                $this->assertSame(2, $wide['listsOnScreen'], 'the wide column is not drawn until the script says so');
                $this->assertFalse($wide['fold']['seen'], 'the phone button shows on a wide screen until the script hides it');
                $this->assertTrue($wide['titleSeen']);
                $browser->screenshot('p598-wide-first-frame');
            } finally {
                $this->cdp($browser, 'Network.setBlockedURLs', ['urls' => []]);
            }
        });
    }
}
