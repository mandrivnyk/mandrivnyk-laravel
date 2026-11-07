<?php

namespace Tests\Browser;

use App\Modules\Sites\Support\CategoryIcons;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-632 (the owner, 07.11): the signs of the catalogue, in a real Chrome.
 *
 * Two things only a browser can say. First, that the drawings are PAINTED: a `<use>` pointing into an
 * external sprite is a reference that can fail silently - a wrong path, a missing symbol, a viewBox nobody
 * set - and the page then shows an element of zero size where a sign should be. Second, that a row with a
 * sign is still a row: the sign before the name, the name still a link, the column still 300 px wide.
 *
 * It also leaves the picture the card asks for - `p632-catalogue-icons-1600.png`, every sign of the set in
 * one column, for the owner to look over and say yes or no to the set itself.
 */
class CatalogueIconsTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    public function test_every_sign_of_the_set_is_painted_beside_its_name_and_the_row_keeps_its_shape(): void
    {
        // One section per sign, named by the word the admin shows for it: the picture is then the list.
        foreach (array_keys(CategoryIcons::ICONS) as $i => $id) {
            $category = $this->category('p632-'.$i, uk: 'Прокат: '.CategoryIcons::ICONS[$id]);
            $category->update(['icon' => $id]);
            $category->translations()->where('locale', 'uk')->update(['short_name' => CategoryIcons::ICONS[$id]]);
        }
        // And one without a sign, which is the ordinary state of a section.
        $bare = $this->category('p632-bare', uk: 'Прокат без значка');
        $bare->translations()->where('locale', 'uk')->update(['short_name' => 'Без значка']);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 1200);
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/p632-0/')->assertPresent('.ct-sidebar .ct-icon');

            [$seen] = $browser->script(<<<'JS'
                const rows = [...document.querySelectorAll('.ct-catalog li')].map(li => {
                    const svg = li.querySelector(':scope > .ct-icon');
                    const link = li.querySelector(':scope > a');
                    const s = svg ? svg.getBoundingClientRect() : null;
                    const a = link ? link.getBoundingClientRect() : null;
                    return {
                        name: link ? link.textContent.trim() : null,
                        icon: svg ? {width: Math.round(s.width), height: Math.round(s.height), left: Math.round(s.left)} : null,
                        // What the <use> actually points at, and whether the browser resolved it.
                        href: svg ? svg.querySelector('use').getAttribute('href') : null,
                        painted: svg ? (s.width > 0 && s.height > 0) : null,
                        linkLeft: a ? Math.round(a.left) : null,
                    };
                });
                return [{rows: rows, sidebar: Math.round(document.querySelector('.ct-sidebar').getBoundingClientRect().width), scroll: document.documentElement.scrollWidth}];
            JS)[0];

            fwrite(STDERR, "\nP-632 catalogue signs: ".json_encode($seen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
            $browser->script("document.querySelector('.ct-sidebar').scrollIntoView({block: 'start'});");
            $browser->screenshot('p632-catalogue-icons-1600');

            $withSign = array_values(array_filter($seen['rows'], fn (array $row) => $row['icon'] !== null));
            $this->assertCount(count(CategoryIcons::ICONS), $withSign, 'every section that chose a sign shows one');

            foreach ($withSign as $row) {
                $this->assertTrue($row['painted'], "«{$row['name']}»: the sign is drawn, not an element of no size ({$row['href']})");
                $this->assertSame(20, $row['icon']['width'], "«{$row['name']}»: and at the size the theme asks");
                $this->assertLessThan($row['linkLeft'], $row['icon']['left'], "«{$row['name']}»: the sign stands BEFORE the name");
            }

            $bare = array_values(array_filter($seen['rows'], fn (array $row) => $row['name'] === 'Без значка'));
            $this->assertCount(1, $bare, 'the section without a sign is on the page');
            $this->assertNull($bare[0]['icon'], 'and carries no sign at all');

            $this->assertSame(300, $seen['sidebar'], 'the column is the 300 px of P-630');
            $this->assertLessThanOrEqual(1600, $seen['scroll'], 'the page does not slide sideways');
        });
    }
}
