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
                    const row = li.querySelector(':scope > .ct-row');
                    const svg = row ? row.querySelector(':scope > .ct-icon') : null;
                    const link = row ? row.querySelector(':scope > a') : null;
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

    /**
     * P-632, the owner's review of 07.11: the row of the CURRENT section, when it also carries a sign, came
     * out as two coral marks with a gap between them - the highlight on the link, the sign beside it still
     * coral on cream. What is asked for here is one pill: the paint on the whole row, the sign white inside
     * it, and the link itself painting nothing of its own.
     *
     * Only a browser can say it. The colours are the CASCADE's answer (`getComputedStyle`), not what any one
     * rule declares, and the two boxes have to be measured against each other to say «one pill».
     */
    public function test_the_current_section_with_a_sign_is_one_pill_and_not_two_coral_marks(): void
    {
        $current = $this->category('p632-current', uk: 'Прокат наметів');
        $current->update(['icon' => 'cat-tent']);
        $current->translations()->where('locale', 'uk')->update(['short_name' => 'Намети']);

        // The bleed showed on a BRANCH: the `<li>` of a section with sub-sections holds them too, so a pill
        // laid on the `<li>` swallowed them. Without children here the test would have gone on saying yes.
        foreach (['1-м', '2-м', 'Прокат зимових наметів'] as $n => $child) {
            $this->category('p632-current-'.$n, uk: $child)->update(['parent_id' => $current->id, 'tree_order' => $n]);
        }

        $other = $this->category('p632-other', uk: 'Прокат рюкзаків');
        $other->update(['icon' => 'cat-backpack']);
        $other->translations()->where('locale', 'uk')->update(['short_name' => 'Рюкзаки']);

        // A branch that is NOT the current one: its `+` is what the owner's addendum is about. The sign
        // lives in the `<details>`, outside the row, so resting on it used to light nothing at all.
        $branch = $this->category('p632-branch', uk: 'Прокат альпіністського спорядження');
        $branch->update(['icon' => 'cat-climbing']);
        $branch->translations()->where('locale', 'uk')->update(['short_name' => 'Альпіністське']);
        $this->category('p632-branch-rope', uk: 'Мотузки')->update(['parent_id' => $branch->id]);

        // A section with NO sign: the owner asks that its pill be the same as one with a sign, so there has
        // to be one of each to put side by side.
        $plain = $this->category('p632-plain', uk: 'Прокат ліхтариків');
        $plain->translations()->where('locale', 'uk')->update(['short_name' => 'Ліхтарики']);

        $probe = <<<'JS'
            const read = li => {
                if (!li) { return null; }
                const span = li.querySelector(':scope > .ct-row');
                const icon = span.querySelector(':scope > .ct-icon');
                const link = span.querySelector(':scope > a');
                const box = span.getBoundingClientRect();
                const a = link.getBoundingClientRect();
                const i = icon.getBoundingClientRect();
                // The children of a branch, if it has any: what the pill must NOT reach.
                const kids = [...li.querySelectorAll('.ct-subnav > li > .ct-row')].map(k => k.getBoundingClientRect());
                return {
                    row: getComputedStyle(span).backgroundColor,
                    li: getComputedStyle(li).backgroundColor,
                    link: getComputedStyle(link).backgroundColor,
                    icon: getComputedStyle(icon).color,
                    text: getComputedStyle(link).color,
                    // One pill means the paint reaches round BOTH, so the sign has to sit inside the box
                    // that carries it, and the link must not stop short of its right edge.
                    iconInsideRow: i.left >= box.left - 1 && i.right <= box.right + 1,
                    // The pill holds the link: a branch keeps 46 px at the right end for its sign, and that
                    // space is INSIDE the pill, so «reaches the end of the row» is read as «contains», not
                    // as «ends where the text ends».
                    linkInsideRow: a.left >= box.left - 1 && a.right <= box.right + 1,
                    rowWiderThanLink: Math.round(box.width) > Math.round(a.width),
                    // P-632, second review: and it must STOP at the line. Every child stands below it.
                    children: kids.length,
                    pillHeight: Math.round(box.height),
                    blockHeight: Math.round(li.getBoundingClientRect().height),
                    childrenBelowThePill: kids.every(k => k.top >= box.bottom - 1),
                };
            };
            const rows = [...document.querySelectorAll('.ct-catalog li')];
            const find = name => {
                const named = li => li.querySelector(':scope > .ct-row > a');
                return rows.find(li => named(li) && named(li).textContent.trim() === name);
            };
            return [{current: read(find('Намети')), other: read(find('Рюкзаки'))}];
        JS;

        $this->browse(function (Browser $browser) use ($probe) {
            foreach ([[1600, 1200, 'desktop'], [390, 844, 'phone']] as [$w, $h, $where]) {
                $this->viewport($browser, $w, $h);
                $browser->visit('http://'.config('sites.prokat.host').':8000/category/p632-current/')->assertPresent('.ct-catalog');

                // On a phone `category-nav.js` serves the accordion folded; the rows have no boxes until it
                // is opened, and a measurement taken on a folded one would be zeroes all the way down.
                if ($where === 'phone') {
                    $browser->script("document.querySelector('.ct-catalog').open = true;");
                    $browser->pause(100);
                }

                [$seen] = $browser->script($probe)[0];
                fwrite(STDERR, "\nP-632 current row ({$where}): ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");
                $browser->screenshot('p632-current-row-'.$where);

                $this->assertSame('rgb(188, 72, 39)', $seen['current']['row'], "{$where}: the coral is on the whole row");
                $this->assertSame('rgba(0, 0, 0, 0)', $seen['current']['li'], "{$where}: and NOT on the block that holds the sub-sections (the owner's second review)");
                $this->assertSame(3, $seen['current']['children'], "{$where}: the section under test is a branch, which is where the bleed showed");
                $this->assertTrue($seen['current']['childrenBelowThePill'], "{$where}: every sub-section stands below the pill, outside it");
                $this->assertGreaterThan($seen['current']['pillHeight'] * 2, $seen['current']['blockHeight'], "{$where}: the branch is far taller than its line, so a pill that matched it would be the bleed");
                $this->assertSame('rgba(0, 0, 0, 0)', $seen['current']['link'], "{$where}: and the link paints nothing of its own, so there is one mark and not two");
                $this->assertSame('rgb(255, 255, 255)', $seen['current']['icon'], "{$where}: the sign is white inside the pill");
                $this->assertSame('rgb(255, 255, 255)', $seen['current']['text'], "{$where}: and so is the name");
                $this->assertTrue($seen['current']['iconInsideRow'], "{$where}: the sign stands inside the pill");
                $this->assertTrue($seen['current']['linkInsideRow'], "{$where}: and the name stands inside the pill");
                $this->assertTrue($seen['current']['rowWiderThanLink'], "{$where}: which is wider than the name alone - the sign of the branch sits in it too");

                // The section that is not current was never the complaint: outlined coral sign on cream.
                $this->assertTrue($seen['other']['linkInsideRow'], "{$where}: the row of a section that is not current holds its name the same way");
                $this->assertSame('rgba(0, 0, 0, 0)', $seen['other']['row'], "{$where}: a section that is not current carries no pill");
                $this->assertSame('rgb(188, 72, 39)', $seen['other']['icon'], "{$where}: and keeps its coral sign");

                // P-632, the owner's fourth review (08.11): under the pointer the ground was the link's
                // alone, so it began AFTER the sign and lit the line in part. A pointer is the only way to
                // ask this - no markup and no declaration says what the cascade answers while hovering.
                $browser->mouseover('.ct-catalog .ct-row:has(> .ct-icon):not(:has(> .ct-active)) > a');
                $browser->pause(120);
                [$hover] = $browser->script(<<<'JS'
                    const row = [...document.querySelectorAll('.ct-catalog .ct-row')].find(r => r.matches(':hover'));
                    if (!row) { return [null]; }
                    const link = row.querySelector(':scope > a');
                    const icon = row.querySelector(':scope > .ct-icon');
                    return [{
                        name: link.textContent.trim(),
                        row: getComputedStyle(row).backgroundColor,
                        link: getComputedStyle(link).backgroundColor,
                        // The ground has to start at the sign, not after it: the sign's box is inside the
                        // painted one, and the painted one is the row.
                        signInsideTheGround: icon.getBoundingClientRect().left >= row.getBoundingClientRect().left - 1,
                    }];
                JS)[0];
                fwrite(STDERR, "P-632 hover ({$where}): ".json_encode($hover, JSON_UNESCAPED_UNICODE).PHP_EOL);
                $browser->screenshot('p632-hover-row-'.$where);

                $this->assertNotNull($hover, "{$where}: the pointer is resting on a row with a sign");
                $this->assertSame('rgb(248, 232, 217)', $hover['row'], "{$where}: the whole row is lit under the pointer, the sign with it");
                $this->assertSame('rgba(0, 0, 0, 0)', $hover['link'], "{$where}: and the link no longer paints a ground of its own, which would have been the half-lit line");
                $this->assertTrue($hover['signInsideTheGround'], "{$where}: the sign stands inside what is lit, not before it");

                // And the current section is untouched by the pointer rule: it keeps its coral.
                $browser->mouseover('.ct-catalog .ct-row:has(> .ct-active)');
                $browser->pause(120);
                $onCurrent = $browser->script("return [getComputedStyle(document.querySelector('.ct-catalog .ct-row:has(> .ct-active)')).backgroundColor];")[0][0];
                $this->assertSame('rgb(156, 54, 27)', $onCurrent, "{$where}: the current row answers the pointer in its own colour, not the tint");

                // P-632, the addendum (08.11): the `+` of a branch stands in the `<details>`, outside the
                // row, and resting on it lit nothing - the one part of the line that did not belong to it.
                // It does now, and the children below still do not.
                $sign = '.ct-catalog li.ct-branch:not(:has(> .ct-row > .ct-active)) > details > summary';
                $browser->mouseover($sign);
                $browser->pause(120);
                [$plus] = $browser->script(<<<'JS'
                    const summary = [...document.querySelectorAll('.ct-catalog li.ct-branch > details > summary')].find(s => s.matches(':hover'));
                    if (!summary) { return [null]; }
                    const li = summary.closest('li.ct-branch');
                    const row = li.querySelector(':scope > .ct-row');
                    const kid = li.querySelector('.ct-subnav > li > .ct-row');
                    return [{
                        name: row.querySelector(':scope > a').textContent.trim(),
                        row: getComputedStyle(row).backgroundColor,
                        // The sign is drawn over the right end of the row, so «the whole line» means the
                        // painted box reaches past it.
                        signInsideTheGround: summary.getBoundingClientRect().right <= row.getBoundingClientRect().right + 1,
                        child: kid ? getComputedStyle(kid).backgroundColor : null,
                    }];
                JS)[0];
                fwrite(STDERR, "P-632 hover on the plus ({$where}): ".json_encode($plus, JSON_UNESCAPED_UNICODE).PHP_EOL);
                $browser->screenshot('p632-hover-plus-'.$where);

                $this->assertNotNull($plus, "{$where}: the pointer is resting on the sign of a branch");
                $this->assertSame('rgb(248, 232, 217)', $plus['row'], "{$where}: resting on the + lights the whole line it opens (the owner's addendum)");
                $this->assertTrue($plus['signInsideTheGround'], "{$where}: and the + stands inside what is lit");
                $this->assertSame('rgba(0, 0, 0, 0)', $plus['child'], "{$where}: the children of the branch stay unlit - the same care the pill needed");

                // P-632, доробка 6 (08.11): the pill of a row WITH a sign and of one WITHOUT must be the
                // same shape - the only difference the eye should find is the sign. Measured as two boxes
                // against each other, because «the same» is about geometry and not about a declaration.
                $box = function (string $name) use ($browser) {
                    $selector = '.ct-catalog .ct-row:has(> a[href$="/category/'.$name.'/"])';
                    $browser->mouseover($selector);
                    $browser->pause(120);

                    // The row is found by its ADDRESS rather than by asking which one is `:hover` - this
                    // way a failure names the row it is about. That the pointer is really on it is said by
                    // the background below, which is the tint only while it is.
                    return $browser->script(<<<JS
                        const row = document.querySelector('{$selector}');
                        if (!row) { return [null]; }
                        const r = row.getBoundingClientRect();
                        const c = getComputedStyle(row);
                        const a = row.querySelector(':scope > a').getBoundingClientRect();
                        return [{
                            name: row.querySelector(':scope > a').textContent.trim(),
                            background: c.backgroundColor,
                            radius: c.borderTopLeftRadius,
                            width: Math.round(r.width),
                            height: Math.round(r.height),
                            left: Math.round(r.left),
                            // Where the text starts differs by the sign and its gap, and by nothing else.
                            textFromTheEdge: Math.round(a.left - r.left),
                            sign: !!row.querySelector(':scope > .ct-icon'),
                        }];
                    JS)[0][0];
                };

                $withSign = $box('p632-other');
                $withNone = $box('p632-plain');
                fwrite(STDERR, "P-632 pills ({$where}): ".json_encode([$withSign, $withNone], JSON_UNESCAPED_UNICODE).PHP_EOL);

                $this->assertNotNull($withSign, "{$where}: the row with a sign is on the page");
                $this->assertNotNull($withNone, "{$where}: and so is the one without");
                $this->assertSame('rgb(248, 232, 217)', $withSign['background'], "{$where}: the pointer is really resting on the row with a sign");
                $this->assertTrue($withSign['sign'], "{$where}: one of the two rows carries a sign");
                $this->assertFalse($withNone['sign'], "{$where}: and the other does not");
                foreach (['background', 'radius', 'width', 'height', 'left'] as $same) {
                    $this->assertSame($withNone[$same], $withSign[$same], "{$where}: the pill's {$same} is the same with a sign and without");
                }
                $this->assertSame(9, $withNone['textFromTheEdge'], "{$where}: with no sign the step of 9 px holds the first letter");
                $this->assertSame(37, $withSign['textFromTheEdge'], "{$where}: with one it holds the sign, and the name follows it");

                // P-632, доробка 5 (08.11): the coral met the cream of the row below it edge to edge. Every
                // row has a gap now, so the colours never touch and the column stays even.
                [$gaps] = $browser->script(<<<'JS'
                    // EVERY row, at every depth, in the order they are drawn - the first measurement took
                    // only the top-level ones, and between two of those lie the open children of a branch,
                    // which read as a gap of 128 px and hid the one place the colours really touched: a
                    // current branch and its own first child.
                    const rows = [...document.querySelectorAll('.ct-catalog .ct-row')]
                        .map(r => r.getBoundingClientRect()).filter(r => r.height > 0).sort((a, b) => a.top - b.top);
                    const between = [];
                    for (let i = 1; i < rows.length; i++) { between.push(Math.round(rows[i].top - rows[i - 1].bottom)); }
                    return [between];
                JS)[0];
                fwrite(STDERR, "P-632 gaps ({$where}): ".json_encode($gaps).PHP_EOL);

                $this->assertNotEmpty($gaps, "{$where}: there are rows to measure between");
                foreach ($gaps as $gap) {
                    $this->assertGreaterThanOrEqual(4, $gap, "{$where}: no two rows touch, so the coral never meets the cream");
                }
                $this->assertSame([4], array_values(array_unique($gaps)), "{$where}: and the gap is the same everywhere - the column is even");
            }
        });
    }
}
