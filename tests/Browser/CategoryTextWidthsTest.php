<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-640 and P-641, the owner's review of 08.11, both about the words under a category listing.
 *
 * Only a browser can answer either. A measure is the used width the layout gives a box, and a gap between
 * two blocks is where their boxes end up - neither is a number any one declaration states, and neither can
 * be read off the markup.
 */
class CategoryTextWidthsTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    public function test_the_description_under_a_listing_takes_the_width_of_its_section(): void
    {
        $category = $this->category('p640-climb', uk: 'Прокат альпіністського спорядження');
        // The description lives on the translation, and the page shows it when the listing is empty.
        $category->translations()->where('locale', 'uk')
            ->update(['description' => '<p>'.str_repeat('Довгий опис категорії, що має тягнутися на всю ширину блоку. ', 14).'</p>']);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 1000);
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/p640-climb/')->assertPresent('.category-description');

            [$seen] = $browser->script(<<<'JS'
                const text = document.querySelector('.category-description');
                const section = text.closest('.ct-section');
                const t = text.getBoundingClientRect();
                const s = section.getBoundingClientRect();
                return [{
                    textWidth: Math.round(t.width),
                    sectionWidth: Math.round(s.width),
                    maxWidth: getComputedStyle(text).maxWidth,
                    // The empty band the owner saw was the difference between the two.
                    bandOnTheRight: Math.round(s.right - t.right),
                }];
            JS)[0];
            fwrite(STDERR, "\nP-640 description: ".json_encode($seen)."\n");
            $browser->screenshot('p640-category-description-1600');

            $this->assertSame('none', $seen['maxWidth'], 'the 880 px measure of a product is gone from here');
            $this->assertSame($seen['sectionWidth'], $seen['textWidth'], 'the description is as wide as the block it sits in');
            $this->assertSame(0, $seen['bandOnTheRight'], 'so there is no empty band down its right-hand side');
        });
    }

    public function test_the_cards_of_the_support_block_stand_clear_of_their_heading(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 1000);
            $browser->visit('http://'.config('sites.prokat.host').':8000/'.config('sites.landings.pages.hike.slug.uk').'/')
                ->assertPresent('.seo-landing--support .seo-landing__grid');

            [$seen] = $browser->script(<<<'JS'
                const block = document.querySelector('.seo-landing--support');
                const h = block.querySelector('h2').getBoundingClientRect();
                const grid = block.querySelector('.seo-landing__grid').getBoundingClientRect();
                return [{gap: Math.round(grid.top - h.bottom)}];
            JS)[0];
            fwrite(STDERR, 'P-641 heading to cards: '.json_encode($seen).PHP_EOL);
            $browser->screenshot('p641-support-1600');

            // 14 px of the heading's own margin plus the 12 the grid now carries. The owner called 14 «майже
            // впритул»; the card asks for 22-26.
            $this->assertGreaterThanOrEqual(22, $seen['gap'], 'the cards no longer begin against the heading');
            $this->assertLessThanOrEqual(30, $seen['gap'], 'and the gap is a gap, not a hole');
        });
    }
}
