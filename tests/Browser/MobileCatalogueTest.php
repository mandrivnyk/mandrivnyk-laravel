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
            const link = li.querySelector('summary a') || li.querySelector('a');
            const sign = details ? getComputedStyle(details.querySelector(':scope > summary > .side__toggle'), '::before') : null;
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
            $browser->visit($this->origin().'/')->pause(400)->scrollIntoView('.side__catalogue');

            $folded = $browser->driver->executeScript(self::READ)[0];

            // The button is there, it is the title of the block on a phone, and it says the sections are away.
            $this->assertFalse($folded['fold']['hidden'], 'the button stayed hidden on a phone, where it is the only way in');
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
            $browser->visit($this->origin().'/')->pause(400)
                ->scrollIntoView('.side__catalogue')->click('.side__fold')->pause(300);

            $first = '#side-catalogue-sections > li:nth-child(1) > details > summary > .side__toggle';
            $second = '#side-catalogue-sections > li:nth-child(2) > details > summary > .side__toggle';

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
            $browser->visit($this->origin().'/category/p598-tur-0/')->pause(400);
            $wide = $browser->driver->executeScript(self::READ)[0];
            $this->assertTrue((bool) $wide['roots'][0]['open'], 'beside the content the branch is open, as P-451 has it');
            $this->assertSame(1, $wide['subsOnScreen']);
            $this->assertSame('"▸"', (string) $wide['roots'][1]['sign'], 'and the sign is the one P-451 drew');
            $this->assertTrue($wide['fold']['hidden'], 'the phone button is on a wide screen, where there is nothing to fold');
            $this->assertTrue($wide['titleSeen'], 'and the title of the block is its own again');
            $this->assertSame(2, $wide['listsOnScreen'], 'the column shows what it always showed');
            $this->assertSame('rgba(0, 0, 0, 0)', $wide['background'], 'the green is the phone\'s, not the column\'s');
            $browser->screenshot('p598-branch-wide');

            // The same page on a phone: behind the button, and folded under it.
            $this->viewport($browser, 375, 700);
            $browser->visit($this->origin().'/category/p598-tur-0/')->pause(400)
                ->scrollIntoView('.side__catalogue');
            $arrived = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame(0, $arrived['listsOnScreen'], 'no list is dumped under the content');

            $browser->click('.side__fold')->pause(300);
            $narrow = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame(0, $narrow['subsOnScreen'], 'the branch the server opened is unfolded on a phone too');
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
            $browser->visit($this->origin().'/')->pause(400)->scrollIntoView('.side__catalogue');

            [$before] = $browser->script('document.querySelector(".side__fold").focus(); return [document.activeElement === document.querySelector(".side__fold"), getComputedStyle(document.querySelector(".side__fold")).outlineColor];');
            $this->assertTrue($before[0], 'the button cannot be focused');

            $browser->keys('.side__fold', '{enter}')->pause(300);
            $after = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('true', $after['fold']['expanded'], 'Enter did not open the sections');
            $this->assertSame(2, $after['listsOnScreen']);
            $this->assertSame($after['fold']['controls'], 'side-catalogue-sections side-catalogue-apart', 'what it announces belongs to the lists it names');
        });
    }
}
