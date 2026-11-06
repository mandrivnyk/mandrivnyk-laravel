<?php

namespace Tests\Browser;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-629, the owner's review of 06.11, his tenth, eleventh and twelfth notes - all three about the row of
 * cards on the home page, and all three invisible to a test that reads markup.
 *
 * 10. The cards are the same HEIGHT and their insides are not: a name of two lines pushes the price, the
 *     deposit and the button of that card ~26 px below its neighbours', so the row reads as crooked.
 * 11. The photograph sat small in the middle of a white square - the picture is wide (1024 x 535), the box
 *     was square, and `contain` then left white bands above and below it.
 * 12. «Умови» stood on a line of its own under the deposit instead of at the end of its line.
 */
class HomeCardsReadAsARowTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const DIR = 'catalogue/p629-cards';

    /**
     * A WIDE photograph, which is what the shop's own are (1024 x 535 on the goods the owner measured) and
     * the whole of his eleventh note: a square box leaves such a picture small between two white bands.
     */
    private function photo(CatalogueProduct $product): void
    {
        $canvas = imagecreatetruecolor(1024, 535);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 235, 235, 235));
        imagesetthickness($canvas, 6);
        imageline($canvas, 0, 535, 1024, 0, imagecolorallocate($canvas, 60, 60, 60));
        $path = self::DIR."/{$product->slug}.jpg";
        ob_start();
        imagejpeg($canvas, null, 80);
        Storage::disk('public')->put($path, (string) ob_get_clean());
        imagedestroy($canvas);
        CatalogueImage::create(['catalogue_product_id' => $product->id, 'path' => $path, 'original_filename' => basename($path), 'ext' => 'jpg', 'width' => 1024, 'height' => 535, 'sort' => 0]);
        app(ImageDerivativeService::class)->generate($path);
    }

    /** Three cards, deliberately unlike one another: a short name, a long one, and one with a new piece to sell. */
    private function row(): void
    {
        $set = CatalogueCollection::create(['legacy_id' => 'promo', 'slug' => 'promo', 'sort' => 1]);
        $set->translations()->create(['locale' => 'uk', 'name' => 'Промо']);
        $cards = [
            ['row-short', 'Намет Alfa', null],
            ['row-long', 'Намет туристичний Terra Incognita Pharaon 4 Alu для чотирьох', null],
            ['row-new', 'Рюкзак Tramp', 5190],
        ];
        foreach ($cards as $i => [$slug, $name, $new]) {
            $product = $this->product($slug, uk: $name);
            $product->update(['is_rentable' => true]);
            $this->photo($product);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
            foreach ([2 => 390, 5 => 600, 10 => 1150] as $day => $price) {
                $tariff->tiers()->create(['day' => $day, 'price' => $price]);
            }
            $used = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3600, 'is_available' => true, 'sort' => 1]);
            $product->update(['main_variant_id' => $used->id]);
            if ($new !== null) {
                CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $new, 'stock' => 4, 'is_available' => true, 'sort' => 0]);
            }
            $set->entries()->create(['catalogue_product_id' => $product->id, 'sort' => $i, 'legacy_id' => 'promo:'.$slug]);
        }
    }

    private const READ = <<<'JS'
        const box = el => { if (!el) { return null; } const r = el.getBoundingClientRect(); return {top: Math.round(r.top + window.scrollY), bottom: Math.round(r.bottom + window.scrollY), width: Math.round(r.width), height: Math.round(r.height)}; };
        return [[...document.querySelectorAll('article.product')].map(card => ({
            name: card.querySelector('h3').textContent.trim().slice(0, 22),
            card: box(card),
            title: box(card.querySelector('h3')),
            photoBox: box(card.querySelector('.product-photo')),
            photo: box(card.querySelector('.product-photo img')),
            price: box(card.querySelector('.rental-price')),
            deposit: box(card.querySelector('.deposit')),
            button: box(card.querySelector('.product-body > .button')),
            buy: box(card.querySelector('.buy-rows')),
            buyButtons: card.querySelectorAll('.buy-rows > a').length,
            // P-629 (12): the link to the terms belongs to the deposit's own line, not to a line of its own.
            termsInsideDeposit: !!card.querySelector('.deposit .deposit-terms'),
            termsOutside: !!card.querySelector('.product-body > .deposit-terms'),
        }))];
    JS;

    public function test_the_cards_of_a_row_line_up_and_their_photographs_fill_their_boxes(): void
    {
        $this->row();

        $this->browse(function (Browser $browser) {
            foreach ([1920, 1600] as $width) {
                $this->viewport($browser, $width, 950);
                $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('article.product');
                $cards = $browser->script(self::READ)[0][0];
                fwrite(STDERR, "\nP-629 cards at {$width}: ".json_encode($cards, JSON_UNESCAPED_UNICODE)."\n");
                $browser->script("document.querySelector('article.product').scrollIntoView({block: 'center'});");
                $browser->screenshot("p629-cards-{$width}");

                $this->assertCount(3, $cards, 'the three cards of the fixture');

                // 10: one line for the prices, one for the buttons, one for the purchase rows.
                foreach (['price', 'button', 'buy'] as $part) {
                    $tops = array_map(fn (array $card) => $card[$part]['top'], $cards);
                    $this->assertLessThanOrEqual(1, max($tops) - min($tops), "{$width}: the {$part} of every card in the row starts on one line (".implode(', ', $tops).')');
                }

                foreach ($cards as $card) {
                    // 11: the picture uses the box it is given. `contain` keeps its shape, so one side fills it.
                    $fillsWidth = $card['photo']['width'] >= $card['photoBox']['width'] - 60;
                    $fillsHeight = $card['photo']['height'] >= $card['photoBox']['height'] - 40;
                    $this->assertTrue($fillsWidth || $fillsHeight, "{$width} {$card['name']}: the photograph fills the box it is in (".json_encode($card['photo']).' in '.json_encode($card['photoBox']).')');
                    $this->assertLessThanOrEqual($card['photoBox']['height'] + 1, $card['photo']['height'], "{$width} {$card['name']}: and is not cut by it");

                    // 13: one button for both lines of buying, whatever they say.
                    $this->assertSame(1, $card['buyButtons'], "{$width} {$card['name']}: one «Купити» for the block, not one per line");

                    // 12: «Умови» at the end of the deposit's line, and on every card.
                    $this->assertTrue($card['termsInsideDeposit'], "{$width} {$card['name']}: the terms stand in the deposit's own line");
                    $this->assertFalse($card['termsOutside'], "{$width} {$card['name']}: and not on a line of their own");
                }
            }
        });
    }
}
