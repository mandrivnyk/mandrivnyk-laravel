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
 * P-493: the cart's own numbers, which only a browser can give - the height of the item's cell, how many lines
 * the name takes, the width of the table against `main`, and whether the page slides sideways.
 *
 * The two names are the owner's own samples, the ones he showed torn into one word a line.
 */
class CartIsFiveColumnsTest extends DuskTestCase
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

    public function test_the_cart_is_five_columns_the_name_reads_in_two_lines_and_the_page_does_not_slide(): void
    {
        $this->priced('p493-snowshoes', self::SNOWSHOES);
        $this->priced('p493-backpack', self::BACKPACK);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1536, 950);
            $this->fill($browser);

            foreach ([1536, 1280, 375] as $width) {
                $this->viewport($browser, $width, 950);
                $browser->visit($this->origin().'/cart/')->assertPresent('.cart__line');
                $m = $this->measure($browser, '.cart__lines', '.cart__item', '.cart__name');
                fwrite(STDERR, "\nP-493 cart at {$width} px: ".json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
                $browser->screenshot("p493-cart-{$width}");

                $this->assertSame(5, $m['columns'], 'five columns, by the owner s sample');
                $this->assertSame(0, $m['depositsInTable'], 'and the deposit is not one of them');
                $this->assertCount(2, $m['cellHeights']);
                foreach ($m['nameLines'] as $index => $lines) {
                    $this->assertLessThanOrEqual($width === 375 ? 4 : 2, $lines, "the name of sample {$index} reads in a glance at {$width} px");
                }
                if ($width > 767) {
                    $this->assertLessThanOrEqual($m['main'], $m['table'], 'the table fits main, so no column is squeezed to min-content');
                    $this->assertSame(1, $m['stripLines'], 'the strip is one line on a wide screen');
                }
                $this->assertLessThanOrEqual($m['inner'], $m['scroll'], 'the page does not slide sideways');
                if ($width === 375) {
                    // P-601 (02.11) turned this round, and on purpose: the inner scroll WAS the defect the owner
                    // named, not the cure for it. The five columns are the desktop's (they are still in the
                    // markup, and the head row above still has five cells); on a phone the line is a column and
                    // nothing scrolls sideways at all. What the phone really shows is measured by MobileCartTest.
                    $this->assertLessThanOrEqual($m['table'], $m['tableScroll'], 'the lines still scroll inside their own box on a phone: that is the sideways scroll of P-601');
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
