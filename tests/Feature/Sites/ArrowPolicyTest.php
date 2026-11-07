<?php

namespace Tests\Feature\Sites;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-635 (the owner, 07.11): the arrow «→» had spread to almost every link of the storefront, and he drew
 * the line himself - it stays on the landing tiles «Готові комплекти» and on «Увесь каталог», and goes
 * from everything else.
 *
 * The list is built FROM DISK, so a new view that reaches for the arrow is red here the day it is written.
 * That is the whole point: the arrow did not spread by decision, it spread by copying, and a policy that
 * lives only in a card is a policy that lasts until the next copy.
 */
class ArrowPolicyTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    public function test_the_arrow_is_drawn_only_where_the_owner_keeps_it(): void
    {
        $found = [];
        foreach ((new Finder)->files()->in(base_path('resources/views/sites/prokat'))->name('*.blade.php') as $file) {
            foreach (explode("\n", $file->getContents()) as $number => $line) {
                if (str_contains($line, '#mn-arrow')) {
                    $found[] = 'resources/views/sites/prokat/'.$file->getRelativePathname().':'.($number + 1);
                }
            }
        }
        sort($found);

        $this->assertSame([
            // The two «Увесь каталог» links - the heading of the categories and of the products. Exactly one
            // arrow each: P-629's round two took the one that was in the WORDS, this is the one that is drawn.
            'resources/views/sites/prokat/home.blade.php:65',
            'resources/views/sites/prokat/home.blade.php:93',
            // The landing tiles «Готові комплекти»: the arrow in its circle is part of the tile's design.
            'resources/views/sites/prokat/partials/v3/kit.blade.php:15',
        ], $found, 'the arrow stays on the kit tiles and «Увесь каталог», and nowhere else (P-635)');
    }

    public function test_the_calls_to_action_of_the_home_page_carry_no_arrow(): void
    {
        $this->category('arrow-cat', uk: 'Прокат наметів')->update(['show_on_homepage' => true]);

        $html = $this->get($this->at('/'))->assertOk()->getContent();

        foreach (['hero_catalogue', 'prices_all', 'faq_all', 'rules'] as $key) {
            // The page asked for is the Ukrainian one; `__()` here runs outside that request, so the
            // language is named rather than assumed.
            $words = __('sites.solar.'.$key, [], 'uk');
            $this->assertSame(1, preg_match('~<a[^>]*>'.preg_quote((string) $words, '~').'(.*?)</a>~s', $html, $link), "«{$words}» is on the page");
            $this->assertStringNotContainsString('mn-arrow', $link[1], "«{$words}» carries no arrow");
        }

        // And the ones that keep theirs still have it - a test that only takes things away would be green
        // on a page with no arrows at all. The landing tiles are taken out of the count first: their arrow
        // is part of the tile, and how many tiles there are is the shop's business, not this claim's.
        $withoutTiles = (string) preg_replace('~<a class="kit".*?</a>~s', '', $html);
        // As many arrows as there are «Увесь каталог» links, and not one more. HOW MANY of those a page
        // shows is the shop's business - the second one stands over the products and a shop with none has
        // no second heading - so the count is read from the page instead of written here (P-433: a number
        // in a claim outlives the measurement that made it).
        $catalogue = substr_count($html, (string) __('sites.solar.whole_catalogue', [], 'uk'));
        $this->assertGreaterThanOrEqual(1, $catalogue, 'at least one «Увесь каталог» is on the page');
        $this->assertSame($catalogue, substr_count($withoutTiles, '#mn-arrow'), 'every «Увесь каталог» keeps exactly one arrow, and nothing else has one');
        $this->assertGreaterThan(0, substr_count($html, 'circle-arrow'), 'and the kit tiles keep theirs');
    }
}
