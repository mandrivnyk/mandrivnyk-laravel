<?php

namespace Tests\Browser;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-493, then P-618: the cart's own numbers, which only a browser can give.
 *
 * P-493 measured a TABLE of five columns and asked whether the name tore into one word a line. The owner
 * replaced that table on 03.11 with a design of his own (docs/design/cart-kit), so what is measured here is
 * the shape he asked for: cards, the summary at the right of a desktop, the same summary stuck to the foot
 * of a phone. The two product names are still his own samples - the ones he showed torn - and they are still
 * the question the width has to answer.
 *
 * The confirmation page below is NOT redesigned and keeps its table; it is measured as it always was, which
 * is also what says that this card stopped where it was told to.
 */
class CartInTheOwnersDesignTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const SNOWSHOES = 'Снігоступи Tramp Wide на прокат';

    private const BACKPACK = 'Рюкзак туристичний на прокат Osprey Aether AG 85';

    private const DIR = 'catalogue/p493-browser';

    private bool $madeLink = false;

    protected function setUp(): void
    {
        parent::setUp();

        $link = public_path('storage');
        if (! file_exists($link) && ! is_link($link)) {
            symlink(storage_path('app/public'), $link);
            $this->madeLink = true;
        }
    }

    protected function tearDown(): void
    {
        Storage::disk('public')->deleteDirectory(self::DIR);
        if ($this->madeLink) {
            @unlink(public_path('storage'));
        }

        parent::tearDown();
    }

    /**
     * A real photo, because the photo is half the measurement: the first column of the eight-column table was
     * 116 px wide and 96 of those were the picture, which is why the name tore. Without an image in the fixture
     * the «after» would be flattering.
     */
    private function photo(CatalogueProduct $product): void
    {
        $canvas = imagecreatetruecolor(750, 441);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 203, 224, 196));
        $path = self::DIR.'/'.$product->slug.'.jpg';
        ob_start();
        imagejpeg($canvas, null, 80);
        Storage::disk('public')->put($path, (string) ob_get_clean());
        imagedestroy($canvas);
        CatalogueImage::create(['catalogue_product_id' => $product->id, 'path' => $path, 'original_filename' => basename($path), 'ext' => 'jpg', 'width' => 750, 'height' => 441, 'sort' => 1]);
        app(ImageDerivativeService::class)->generate($path);
    }

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private function priced(string $slug, string $name): CatalogueProduct
    {
        $product = $this->product($slug, uk: $name);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        // The deposit of the storefront comes from the used price (half of it, P-464), and without one there
        // is no deposit at all and so no strip to measure.
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 7600, 'is_available' => true, 'sort' => 0]);
        $this->photo($product);

        return $product;
    }

    private function fill(Browser $browser): void
    {
        foreach (['p493-snowshoes', 'p493-backpack'] as $slug) {
            $browser->visit($this->origin().'/product/'.$slug.'/')->assertPresent('[data-calculator]');
            $browser->script(<<<'JS'
                const set = (name, value) => {
                    const el = document.querySelector(`[data-calculator] input[name="${name}"]`);
                    el.value = value;
                    el.dispatchEvent(new Event('input', {bubbles: true}));
                    el.dispatchEvent(new Event('change', {bubbles: true}));
                };
                set('from', '2031-03-04');
                set('to', '2031-03-07');
            JS);
            $browser->pause(700)->addToTheCart();
        }
    }

    /** The measuring script: one place, so the cart and the confirmation are measured the same way. */
    private function measure(Browser $browser, string $table, string $cell, string $name): array
    {
        $js = <<<'JS'
            // How many VISUAL lines: the rects of a range are one per inline box, so a paragraph of spans gives
            // seventeen of them on one line. Distinct tops are the lines (the lesson of P-474, one step further).
            const lines = (el) => {
                const range = document.createRange();
                range.selectNodeContents(el);
                return new Set([...range.getClientRects()].map(r => Math.round(r.top))).size;
            };
            const table = document.querySelector('__TABLE__');
            const main = document.querySelector('main');
            const cells = [...document.querySelectorAll('__CELL__')];
            const strip = document.querySelector('.cart__strip .deposit');
            return [{
                columns: table.querySelectorAll('thead th').length,
                depositsInTable: table.querySelectorAll('.deposit').length,
                table: Math.round(table.getBoundingClientRect().width),
                tableScroll: table.scrollWidth,
                main: Math.round(main.getBoundingClientRect().width),
                cellHeights: cells.map(c => Math.round(c.getBoundingClientRect().height)),
                nameLines: [...document.querySelectorAll('__NAME__')].map(lines),
                stripLines: strip ? lines(strip) : 0,
                stripHeight: strip ? Math.round(strip.getBoundingClientRect().height) : 0,
                scroll: document.documentElement.scrollWidth,
                inner: window.innerWidth,
            }];
        JS;

        return $browser->script(str_replace(['__TABLE__', '__CELL__', '__NAME__'], [$table, $cell, $name], $js))[0][0];
    }

    public function test_the_cart_wears_the_owners_design_at_every_width(): void
    {
        $this->priced('p493-snowshoes', self::SNOWSHOES);
        $this->priced('p493-backpack', self::BACKPACK);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1536, 950);
            $this->fill($browser);

            $read = <<<'JS'
                const lines = (el) => {
                    const range = document.createRange();
                    range.selectNodeContents(el);
                    return new Set([...range.getClientRects()].map(r => Math.round(r.top))).size;
                };
                const box = (el) => { const r = el.getBoundingClientRect(); return {left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top), bottom: Math.round(r.bottom), w: Math.round(r.width), h: Math.round(r.height)}; };
                const cards = [...document.querySelectorAll('.mc-item')];
                const summary = document.querySelector('.mc-checkout');
                const deposit = document.querySelector('.mc-deposit .deposit');
                return [{
                    cards: cards.length,
                    tables: document.querySelectorAll('main table').length,
                    firstCard: box(cards[0]),
                    summary: box(summary),
                    summaryStuck: getComputedStyle(summary).position,
                    // P-626: how much room the page keeps at its foot for the panel that stands there.
                    reserved: Math.round(parseFloat(getComputedStyle(document.body).paddingBottom) || 0),
                    nameLines: [...document.querySelectorAll('.cart__name')].map(lines),
                    badge: (document.querySelector('.mc-badge') || {}).textContent.replace(/\s+/g, ' ').trim(),
                    sections: [...document.querySelectorAll('.mc-section-title')].map(s => s.textContent.replace(/\s+/g, ' ').trim()),
                    depositLines: deposit ? lines(deposit) : 0,
                    depositSaid: deposit ? deposit.textContent.replace(/\s+/g, ' ').trim().slice(0, 24) : null,
                    takes: (document.querySelector('[data-cart-takes]') || {}).textContent,
                    payable: (document.querySelector('.cart__payable') || {}).textContent,
                    main: Math.round(document.querySelector('main').getBoundingClientRect().width),
                    scroll: document.documentElement.scrollWidth,
                    inner: window.innerWidth,
                    height: window.innerHeight,
                }];
            JS;

            foreach ([1536, 1280, 375] as $width) {
                $this->viewport($browser, $width, 950);
                $browser->visit($this->origin().'/cart/')->assertPresent('.mc-item');
                $m = $browser->driver->executeScript($read)[0];
                fwrite(STDERR, "\nP-618 cart at {$width} px: ".json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
                $browser->screenshot("p618-cart-{$width}");

                // The shape: cards, not a table. The confirmation page keeps its own, and is measured below.
                $this->assertSame(2, $m['cards'], 'two lines, two cards');
                $this->assertSame(0, $m['tables'], 'the cart still draws a table');
                $this->assertSame('Позицій: 2', $m['badge'], 'the badge beside the heading does not count the lines');
                $this->assertSame(['Оренда Позицій: 2'], $m['sections'], 'the section does not name itself and its count');

                // The deposit is the server's SENTENCE in its own block, never a number this page worked out.
                $this->assertGreaterThan(0, $m['depositLines'], 'the deposit block is empty');
                $this->assertStringStartsWith('Разом застава', (string) $m['depositSaid']);

                $this->assertSame('2', $m['takes'], 'the summary does not say what it will take');
                $this->assertNotSame('', trim((string) $m['payable']), 'the summary names no sum');
                $this->assertLessThanOrEqual($m['inner'], $m['scroll'], 'the page slides sideways');
                foreach ($m['nameLines'] as $index => $lines) {
                    $this->assertLessThanOrEqual($width === 375 ? 4 : 2, $lines, "the name of sample {$index} reads in a glance at {$width} px");
                }

                if ($width > 899) {
                    // A column at the RIGHT of the cards, and sticky, so it stays in sight down a long cart.
                    $this->assertSame('sticky', $m['summaryStuck']);
                    $this->assertGreaterThanOrEqual($m['firstCard']['right'], $m['summary']['left'], 'the summary is not to the right of the lines');
                    // P-626: both numbers are rounded from fractions - in the solar frame `main` is 1113.x wide
                    // and the span of the two columns 1113.y - so a difference of one pixel is the rounding,
                    // not an overflow. Anything a person could see is wider than that.
                    $this->assertLessThanOrEqual($m['main'] + 1, $m['summary']['right'] - $m['firstCard']['left'] + 1, 'the two columns do not fit main');
                } else {
                    // On a phone the same block is the panel at the foot of the window, where the thumb is.
                    $this->assertSame('sticky', $m['summaryStuck']);
                    $this->assertLessThan($m['firstCard']['left'], $m['summary']['left'], 'the panel does not reach the edges of the screen');
                    // P-626: this used to ask that the panel begin below the FIRST card, which held only
                    // while that card was short enough - it is a fixed panel at the foot of the window, and
                    // where a card ends says nothing about it. What the claim is really about is that the
                    // panel is the width of the screen rather than a column beside the cards (the line
                    // above), and that the page keeps room for it so the end of the cart is not hidden
                    // behind it. That room is what is measured now.
                    $this->assertGreaterThanOrEqual($m['summary']['bottom'] - $m['summary']['top'], $m['reserved'], 'the page keeps no room for the panel, so the last card hides behind it');
                    // And it stands ABOVE the storefront's own bottom bar, which is fixed and 46 px tall: at
                    // `bottom: 0` the bar covered «Оформити заявку» outright (measured 03.11).
                    $this->assertLessThanOrEqual($m['height'] - 46, $m['summary']['bottom'], 'the bottom bar covers the panel');
                }
            }
        });
    }

    public function test_the_confirmation_is_measured_the_same_way(): void
    {
        $this->priced('p493-snowshoes', self::SNOWSHOES);
        $this->priced('p493-backpack', self::BACKPACK);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1536, 950);
            $this->fill($browser);

            $browser->visit($this->origin().'/checkout/')
                ->type('#checkout-name', 'Орест Покупець')->type('#checkout-phone', '+38 (050) 123-45-67')
                ->pressClearOfTheBar('button[type=submit]')->waitForLocation('/checkout/delivery/')
                ->radio('method', 'pickup')->pressClearOfTheBar('button[type=submit]')->waitForLocation('/checkout/confirm/')
                ->assertPresent('.checkout__line');

            $m = $this->measure($browser, '.checkout__lines', '.checkout__item', '.checkout__name');
            fwrite(STDERR, "\nP-493 confirm at 1536 px: ".json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p493-confirm-1536');

            $this->assertSame(4, $m['columns'], 'four here: nothing to remove and no quantity to change');
            $this->assertSame(0, $m['depositsInTable']);
            $this->assertSame(1, $m['stripLines'], 'the same strip, one line');
            $this->assertLessThanOrEqual($m['main'], $m['table']);
            $this->assertLessThanOrEqual($m['inner'], $m['scroll']);
            foreach ($m['nameLines'] as $lines) {
                $this->assertLessThanOrEqual(2, $lines);
            }
        });
    }
}
