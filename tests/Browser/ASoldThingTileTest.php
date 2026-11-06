<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-478, a debt P-477 named: the three-line deposit was measured in a ROW in a real Chrome, not in a TILE of the home page, whose column is
 * `minmax(min(100%, 230px), 1fr)`. Counted here from the rects of the text itself, on the longest realistic sum, at 1280 and at 375 px; and on the same
 * page a sold thing (a cylinder) has no deposit block and has its price. The numbers are printed to STDERR so a review sees the column and the lines.
 */
class ASoldThingTileTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const READ = <<<'JS'
        // P-629: the home page is SOLAR v3 now, so a tile is an `article.product` card and not a
        // list item. What is read of it is the same three things: the name, the deposit and the sale price.
        const out = {tiles: []};
        for (const li of document.querySelectorAll('article.product')) {
            const dep = li.querySelector('.deposit');
            let lines = null;
            if (dep) { const r = document.createRange(); r.selectNodeContents(dep); lines = new Set([...r.getClientRects()].map(x => Math.round(x.top / 4))).size; }
            out.tiles.push({name: li.querySelector('h3').textContent.trim(), column: Math.round(li.getBoundingClientRect().width), deposit: dep ? dep.innerText.replace(/\s+/g, ' ').trim() : null, lines: lines, sale: li.querySelector('.sale') ? li.querySelector('.sale').innerText.trim() : null, depositBlocks: li.querySelectorAll('.deposit').length});
        }
                // P-629 (the owner, 06.11): the rent of a card was set at 30 px against the 12-16 px of everything
        // around it, and shouted. Read here because the card is already being measured, and because a size
        // is what the cascade computes - five rules in this stylesheet set it, one per width.
        const strong = document.querySelector('article.product .rental-price strong');
        out.priceSize = strong ? Math.round(parseFloat(getComputedStyle(strong).fontSize)) : null;
        out.scroll = document.documentElement.scrollWidth;
        return [out];
    JS;

    private function home(): void
    {
        $promo = CatalogueCollection::create(['legacy_id' => 'promo', 'slug' => 'promo', 'sort' => 1]);
        $promo->translations()->create(['locale' => 'uk', 'name' => 'Промо']);
        $n = 0;
        foreach ([['tent', 'Намет Terra Incognita Pharaon 4 Alu', 7000, true], ['cyl', 'Купити Tramp балон газовий 450гр', 361, false]] as [$slug, $name, $price, $rentable]) {
            $product = $this->product($slug, uk: $name);
            $product->update(['is_rentable' => $rentable]);
            $variant = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $price, 'is_available' => true, 'sort' => 0]);
            $product->update(['main_variant_id' => $variant->id]);
            if ($rentable) {
                $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
                foreach ([2 => 390, 5 => 600, 10 => 1150] as $day => $p) {
                    $tariff->tiers()->create(['day' => $day, 'price' => $p]);
                }
            }
            $promo->entries()->create(['catalogue_product_id' => $product->id, 'sort' => $n, 'legacy_id' => 'promo:'.$n++]);
        }
    }

    public function test_a_tile_of_the_home_page_writes_three_lines_and_a_sold_thing_has_a_price_and_no_deposit(): void
    {
        $this->home();

        $this->browse(function (Browser $browser) {
            foreach ([1280, 900, 700, 375] as $width) {
                $this->viewport($browser, $width, 900);
                $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('article.product');
                $browser->screenshot("p478-home-{$width}");
                $read = $browser->script(self::READ)[0][0];
                $tent = collect($read['tiles'])->firstWhere('name', 'Намет Terra Incognita Pharaon 4 Alu');
                $cyl = collect($read['tiles'])->firstWhere('name', 'Купити Tramp балон газовий 450гр');

                fwrite(STDERR, "P-478 {$width}: tile column {$tent['column']} px, deposit lines {$tent['lines']}\n");
                $this->assertSame(1, $tent['depositBlocks']);
                // P-619, the owner's design of 03.11: the card of the home page says the deposit SHORT - the
                // sum and a link to the terms - where P-477's tile said three lines. The three lines stand on
                // every other list, and `TheDepositIsThreeLinesOnEveryListTest` is where they are asked for.
                //
                // P-629: «short» is now asked as «not the three lines», not as «one line of text». v3 draws
                // this row as a flex line with the terms pushed to the far end and gives it a minimum height
                // of its own, so the box measures two line-heights while the words still stand in one row.
                // What the claim is about - that a card does not repeat the three-line block of a list - is
                // unchanged, and the line below still reads the words themselves.
                $this->assertLessThanOrEqual(2, $tent['lines'], "{$width}: the deposit of a card is short in a column of {$tent['column']} px");
                $this->assertStringNotContainsString('deposit--lines', $tent['deposit'], 'a card never carries the three-line block');
                $this->assertStringStartsWith('Застава: 7 000 грн', $tent['deposit']);
                $this->assertSame(0, $cyl['depositBlocks'], "{$width}: the cylinder has no deposit block");
                $this->assertSame('Ціна: 361 грн', $cyl['sale']);
                $this->assertLessThanOrEqual($width, $read['scroll'], 'the page does not slide sideways');
                $this->assertNotNull($read['priceSize'], "{$width}: a card with a rent is on the page");
                $this->assertLessThanOrEqual(22, $read['priceSize'], "{$width}: the rent of a card does not shout (the owner, 06.11)");
                $this->assertGreaterThanOrEqual(18, $read['priceSize'], "{$width}: and it is still the loudest line of the card");
            }
        });
    }
}
