<?php

namespace Tests\Feature\Sites;

use App\Modules\Sites\Support\StorefrontMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-654 (the owner, 03.12): a section is named in FULL wherever it is named.
 *
 * P-620 gave categories a short label of their own - «Намети» for «Прокат наметів» - because his mockup's
 * catalogue tree was short words. He has withdrawn it, and not on taste: only part of the sections ever had
 * one typed, so the menu read as a mixture of «Намети» and «Прокат тентів…», and a one-word anchor is worth
 * less to a search engine than the key phrase the full name already is.
 *
 * This is the test that was CategoryShortNamesTest turned around. What it guards is that the feature is gone
 * whole and not just hidden: no short label is printed in any of the three places that used to print one,
 * the menu carries no such key for a view to reach for, and the column is off the table. A test asserting
 * only the drawn names would stay green over a column nobody ever filled.
 *
 * The short name of a PRODUCT (P-257: the board, the fleet map) is a different feature and is not touched
 * here; its own tests say so.
 */
class CategoryNamesInFullTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** Five roots, so the bar (four) overflows into «Ще» and both lists are exercised. */
    private function catalogue(): void
    {
        $tents = $this->category('p654-tents', uk: 'Прокат наметів', ru: 'Прокат палаток');
        $this->category('p654-two', uk: 'Прокат двомісних наметів', ru: 'Прокат двухместных палаток')->update(['parent_id' => $tents->id]);
        $this->category('p654-bags', uk: 'Прокат спальників', ru: 'Прокат спальников');
        $this->category('p654-packs', uk: 'Прокат рюкзаків', ru: 'Прокат рюкзаков');
        $this->category('p654-mats', uk: 'Прокат килимків', ru: 'Прокат ковриков');
        $this->category('p654-repair', uk: 'Ремонт туристичного спорядження', ru: 'Ремонт туристического снаряжения');
    }

    /** @return list<string> the names a region of the page prints, in its own order */
    private function names(string $html, string $pattern): array
    {
        $this->assertSame(1, preg_match($pattern, $html, $region), 'the region is on the page');
        preg_match_all('~<a href="/(?:ru/)?category/[^"]+"[^>]*>([^<]+)</a>~', $region[0], $m);

        return array_map('trim', $m[1]);
    }

    public function test_the_side_catalogue_the_bar_and_its_panels_all_say_the_full_name(): void
    {
        $this->catalogue();

        foreach ([
            'uk' => ['/category/p654-bags/', 'Прокат наметів', 'Прокат двомісних наметів', 'Прокат спальників'],
            'ru' => ['/ru/category/p654-bags/', 'Прокат палаток', 'Прокат двухместных палаток', 'Прокат спальников'],
        ] as [$path, $root, $child, $other]) {
            $html = $this->get($this->at($path))->assertOk()->getContent();

            $aside = $this->names($html, '~<aside class="ct-sidebar".*?</aside>~s');
            $this->assertContains($root, $aside, 'the side catalogue says the whole name of a section');
            $this->assertContains($child, $aside, 'and of a sub-section');
            $this->assertContains($other, $aside);

            // The header: the bar itself, the panel that hangs under a branch, and the «Ще» list - one
            // region, because that is how the markup nests them.
            $header = $this->names($html, '~<nav aria-label="[^"]*" id="v3-nav">.*?</nav>~s');
            $this->assertContains($root, $header, 'the bar says the whole name too');
            $this->assertContains($child, $header, 'and so does the panel under it');
            $this->assertNotContains('Намети', $header);

            // Nothing anywhere on the page is the one-word form of a section's name.
            foreach (['>Намети<', '>Палатки<', '>Спальники<', '>Рюкзаки<', '>Килимки<', '>Ремонт<'] as $shortened) {
                $this->assertStringNotContainsString($shortened, $html, 'no section is named by a short label any more');
            }
        }
    }

    public function test_the_menu_carries_no_short_label_for_a_view_to_reach_for(): void
    {
        $this->catalogue();

        $menu = StorefrontMenu::for('uk');
        $nodes = [...$menu['bar'], ...$menu['more'], ...$menu['tree'], ...$menu['apart']];
        $this->assertNotSame([], $nodes);

        $walk = function (array $node) use (&$walk): void {
            $this->assertArrayNotHasKey('short', $node, "the node of «{$node['name']}» carries no short label");
            $this->assertNotSame('', $node['name']);
            array_map($walk, $node['children']);
        };
        array_map($walk, $nodes);
    }

    public function test_the_column_is_off_the_table(): void
    {
        $this->assertFalse(
            Schema::hasColumn('catalogue_category_translations', 'short_name'),
            'P-654: the short label of a category is withdrawn as a feature, column and all'
        );
        // The products keep theirs: a different feature, different consumers (P-257).
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'short_name'));
    }
}
