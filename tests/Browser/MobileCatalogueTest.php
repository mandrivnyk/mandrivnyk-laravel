<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueCategory;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-598: on a phone the catalogue is an accordion of roots, as the live site has it - every root a folded row, a tap
 * opens the sub-sections of THAT one. Before this card the markup was already `<details>` (P-451), but a phone saw
 * the whole of the first root's list at once.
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

        foreach ([['p598-tur', 'Прокат туристичного спорядження', ['намети', 'спальники']], ['p598-mebli', 'Прокат меблів', ['столи']], ['p598-remont', 'Ремонт спорядження', []]] as [$slug, $name, $children]) {
            $root = $this->category($slug, uk: $name);
            foreach ($children as $i => $child) {
                $kid = $this->category($slug.'-'.$i, uk: $child);
                CatalogueCategory::whereKey($kid->id)->update(['parent_id' => $root->id]);
            }
        }
    }

    private const READ = <<<'JS'
        const roots = [].map.call(document.querySelectorAll('.side__catalogue > ul > li'), li => {
            const details = li.querySelector(':scope > details');
            const sub = li.querySelector(':scope > details > ul');
            return {
                name: (li.querySelector('summary a') || li.querySelector('a')).textContent.trim(),
                foldable: !!details,
                open: details ? details.open : null,
                subSeen: sub ? sub.checkVisibility() : false,
                sign: details ? getComputedStyle(details.querySelector('.side__toggle'), '::before').content : null,
            };
        });
        return [{roots, subsOnScreen: [].filter.call(document.querySelectorAll('.side__catalogue > ul > li > details > ul'), u => u.checkVisibility()).length}];
    JS;

    public function test_on_a_phone_every_root_is_folded_and_a_tap_opens_one(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 700);
            $browser->visit($this->origin().'/')->pause(400);

            $seen = $browser->driver->executeScript(self::READ)[0];

            $this->assertCount(3, $seen['roots']);
            $this->assertSame(0, $seen['subsOnScreen'], 'nothing of the tree is open when the page arrives');
            foreach ($seen['roots'] as $root) {
                $this->assertFalse((bool) $root['open'], $root['name'].' arrives open');
            }
            // A root with children shows a sign; the leaf «Ремонт спорядження» has none, as on the live site.
            $this->assertTrue($seen['roots'][0]['foldable']);
            $this->assertFalse($seen['roots'][2]['foldable'], 'a root with no sub-sections is a plain row, with no sign');

            $browser->screenshot('p598-mobile-folded');

            // A tap opens THAT root and leaves the others folded.
            $browser->script('document.querySelector(".side__catalogue > ul > li > details > summary .side__toggle").click();');
            $browser->pause(300);
            $after = $browser->driver->executeScript(self::READ)[0];

            $this->assertTrue((bool) $after['roots'][0]['open']);
            $this->assertFalse((bool) $after['roots'][1]['open'], 'the other root stayed folded - an accordion, not a tree');
            $this->assertSame(1, $after['subsOnScreen']);

            $browser->screenshot('p598-mobile-open');
        });
    }

    /**
     * The case the owner photographed: standing INSIDE a root, where the server opens that branch on purpose
     * (P-451) - right beside the content on a wide screen, and the whole first screen of the block on a phone.
     */
    public function test_the_branch_the_visitor_stands_in_is_folded_on_a_phone_and_open_on_a_wide_screen(): void
    {
        $this->browse(function (Browser $browser) {
            // The wide screen first: nothing of P-451 may move there.
            $this->viewport($browser, 1280, 900);
            $browser->visit($this->origin().'/category/p598-tur-0/')->pause(400);
            $wide = $browser->driver->executeScript(self::READ)[0];
            $this->assertTrue((bool) $wide['roots'][0]['open'], 'beside the content the branch is open, as P-451 has it');
            $this->assertSame(1, $wide['subsOnScreen']);
            $this->assertSame('"▸"', (string) $wide['roots'][1]['sign'], 'and the sign is the one P-451 drew');
            $browser->screenshot('p598-branch-wide');

            // The same page on a phone: folded, every root of it.
            $this->viewport($browser, 375, 700);
            $browser->visit($this->origin().'/category/p598-tur-0/')->pause(400);
            $narrow = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame(0, $narrow['subsOnScreen'], 'no list is dumped under the content');
            foreach ($narrow['roots'] as $root) {
                $this->assertFalse((bool) $root['open'], $root['name'].' is open on a phone');
            }
            $this->assertSame('"+"', (string) $narrow['roots'][0]['sign'], 'and a foldable root says «+», as the live site does');
            $browser->screenshot('p598-branch-phone');

            // A tap still opens the one tapped, and the sign turns.
            $browser->script('document.querySelector(".side__catalogue > ul > li > details > summary .side__toggle").click();');
            $browser->pause(300);
            $after = $browser->driver->executeScript(self::READ)[0];
            $this->assertTrue((bool) $after['roots'][0]['open']);
            $this->assertSame('"−"', (string) $after['roots'][0]['sign']);
            $this->assertSame(1, $after['subsOnScreen'], 'one, not all');
        });
    }
}
