<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-654 (the owner, 03.12): every section is named in FULL - «Прокат наметів», never «Намети».
 *
 * The naming itself is settled without a browser (tests/Feature/Sites/CategoryNamesInFullTest). What is
 * NOT is the consequence the owner asked about: the horizontal bar of the header used to carry short
 * words and now carries «Прокат …» four times over. Whether that still fits on one line, without
 * wrapping into a second row or pushing the page sideways, is a question about DRAWN boxes - the bar is
 * a flex row with `justify-content:space-between` and a font size that changes with the width - and no
 * test reading the stylesheet can answer it.
 *
 * What is measured: every link of the bar sits on ONE line with the others (their tops agree), the names
 * are not clipped (`scrollWidth` fits `clientWidth`), the page does not slide sideways, and the drawn
 * text is the full name rather than the short label of P-620. The side catalogue is read the same way at
 * the same widths, because it is where the short labels were actually shown.
 */
class MenuFullNamesTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    /** Every name this fixture gives a section; the bar may draw any four of them, in its own order. */
    private const FULL = [
        'Прокат наметів',
        'Прокат спальників',
        'Прокат рюкзаків',
        'Прокат килимків',
        'Ремонт туристичного спорядження',
    ];

    private const READ = <<<'JS'
        const nav = document.querySelector('#v3-nav');
        const links = [...nav.querySelectorAll(':scope > a, :scope > .nav-branch > a')];
        const catalogue = [...document.querySelectorAll('.ct-catalog .ct-row > a')];
        const box = nav.getBoundingClientRect();
        const read = el => {
            const r = el.getBoundingClientRect();
            return {
                text: el.textContent.trim(),
                top: Math.round(r.top),
                width: Math.round(r.width),
                clipped: el.scrollWidth > el.clientWidth + 1,
            };
        };
        return [{
            bar: links.map(read),
            barRows: new Set(links.map(el => Math.round(el.getBoundingClientRect().top))).size,
            navOverflow: Math.round(nav.scrollWidth - Math.round(box.width)),
            catalogue: catalogue.map(read),
            scroll: document.documentElement.scrollWidth,
        }];
    JS;

    private function content(): void
    {
        $tents = $this->category('p654-tents', uk: 'Прокат наметів');
        $this->category('p654-two', uk: 'Прокат двомісних наметів')->update(['parent_id' => $tents->id]);
        $this->category('p654-bags', uk: 'Прокат спальників');
        $this->category('p654-packs', uk: 'Прокат рюкзаків');
        $this->category('p654-mats', uk: 'Прокат килимків');
        $this->category('p654-repair', uk: 'Ремонт туристичного спорядження');

        $product = $this->product('p654-tent', uk: 'Намет двомісний');
        $product->categories()->attach($tents->id);
        $product->update(['catalogue_category_id' => $tents->id]);
    }

    public function test_the_bar_and_the_side_catalogue_say_the_whole_name_and_the_bar_keeps_one_line(): void
    {
        $this->content();

        $this->browse(function (Browser $browser) {
            foreach ([1920, 1440, 1280] as $width) {
                $this->viewport($browser, $width, 1000);
                $browser->visit('http://'.config('sites.prokat.host').':8000/product/p654-tent/')->assertPresent('#v3-nav');
                $browser->pause(300);
                $seen = $browser->script(self::READ)[0][0];
                $browser->screenshot("p654-menu-{$width}");

                fwrite(STDERR, "\nP-654 menu at {$width} px: ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");

                $this->assertNotSame([], $seen['bar'], "{$width}: the bar has links");
                $this->assertSame(1, $seen['barRows'], "{$width}: the bar is still ONE line - the full names did not wrap it");
                $this->assertLessThanOrEqual(1, $seen['navOverflow'], "{$width}: and does not scroll sideways inside itself");
                $this->assertLessThanOrEqual($width, $seen['scroll'], "{$width}: the page does not slide sideways");

                foreach ($seen['bar'] as $i => $link) {
                    $this->assertContains($link['text'], self::FULL, "{$width} bar {$i}: «{$link['text']}» is a whole name, not a short label");
                    $this->assertFalse($link['clipped'], "{$width} bar {$i}: «{$link['text']}» is not clipped");
                }

                $catalogue = array_column($seen['catalogue'], 'text');
                $this->assertContains('Прокат наметів', $catalogue, "{$width}: the side catalogue says the whole name");
                $this->assertContains('Прокат двомісних наметів', $catalogue, "{$width}: and so does a sub-section");
                $this->assertNotContains('Намети', $catalogue, "{$width}: the short label of P-620 is gone");
                foreach ($seen['catalogue'] as $i => $row) {
                    $this->assertFalse($row['clipped'], "{$width} catalogue {$i}: «{$row['text']}» is not clipped");
                }
            }
        });
    }
}
