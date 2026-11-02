<?php

namespace Tests\Browser;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-476: the big photo of a product says it enlarges. Until now only `cursor: zoom-in` did, and a finger or a keyboard has no cursor.
 * In a real Chrome, because the sign is a pseudo-element: a computed style and a rectangle, which no test that reads the stylesheet sees.
 *
 * The same test MEASURES what the picture really gets, because the card asks "can the drawing be read" and the answer is pixels:
 * the real sizes of the real data (the composite 532 x 313, the wide drawing 870 x 317, the small gif 400 x 320) are drawn here, and the
 * painted size is taken from the browser, in the 4:3 box of the page and in the lightbox. The figures are printed to STDERR.
 */
class GalleryZoomSignTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const DIR = 'catalogue/p476-browser';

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

    private function photo(CatalogueProduct $product, int $sort, int $width, int $height): void
    {
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 240, 240, 240));
        imagesetthickness($canvas, 4);
        imageline($canvas, 0, $height, $width, 0, imagecolorallocate($canvas, 60, 60, 60));
        $path = self::DIR."/{$product->slug}-{$sort}.jpg";
        ob_start();
        imagejpeg($canvas, null, 80);
        Storage::disk('public')->put($path, (string) ob_get_clean());
        imagedestroy($canvas);
        CatalogueImage::create(['catalogue_product_id' => $product->id, 'path' => $path, 'original_filename' => basename($path), 'ext' => 'jpg', 'width' => $width, 'height' => $height, 'sort' => $sort]);
        app(ImageDerivativeService::class)->generate($path);
    }

    private function page(string $slug): string
    {
        return 'http://'.config('sites.prokat.host').':8000/product/'.$slug.'/';
    }

    /** The picture of the big place: its box, what is painted in it (object-fit: contain), and the sign's computed style and place. */
    private const READ = <<<'JS'
        const a = document.querySelector('.gallery > li.is-active a');
        const img = a.querySelector('img');
        const box = img.getBoundingClientRect();
        const bw = img.clientWidth, bh = img.clientHeight;
        const scale = Math.min(bw / img.naturalWidth, bh / img.naturalHeight);
        const sign = getComputedStyle(a, '::after');
        const ar = a.getBoundingClientRect();
        const cx = ar.right - parseFloat(sign.right) - parseFloat(sign.width) / 2;
        const cy = ar.bottom - parseFloat(sign.bottom) - parseFloat(sign.height) / 2;
        const hit = document.elementFromPoint(cx, cy);
        return [{boxW: bw, boxH: bh, natW: img.naturalWidth, natH: img.naturalHeight, paintedW: Math.round(img.naturalWidth * scale), paintedH: Math.round(img.naturalHeight * scale),
            content: sign.content, position: sign.position, width: sign.width, height: sign.height, events: sign.pointerEvents, image: sign.backgroundImage.slice(0, 22),
            inside: cx - 18 >= ar.left && cx + 18 <= ar.right && cy - 18 >= ar.top && cy + 18 <= ar.bottom, hit: hit === img || hit === a, scroll: document.documentElement.scrollWidth, bottom: Math.round(ar.bottom + window.scrollY)}];
    JS;

    public function test_the_big_photo_carries_a_sign_that_it_enlarges_and_the_pixels_the_drawing_gets_are_measured(): void
    {
        $composite = $this->product('p476-composite');
        $this->photo($composite, 1, 532, 313);
        $this->photo($composite, 2, 870, 317);
        $this->photo($composite, 3, 400, 320);

        $this->browse(function (Browser $browser) {
            foreach ([[1280, 900], [375, 812]] as [$width, $height]) {
                $this->viewport($browser, $width, $height);
                $browser->visit($this->page('p476-composite'))->assertPresent('.gallery > li.is-active');
                $browser->waitUsing(5, 100, fn () => $browser->script("return document.querySelector('.gallery > li.is-active img').naturalWidth;")[0] > 0);

                $row = $browser->script(self::READ)[0][0];
                $this->assertSame('""', $row['content'], "{$width} px: the sign is drawn");
                $this->assertSame('absolute', $row['position']);
                $this->assertSame('36px', $row['width']);
                $this->assertSame('36px', $row['height']);
                $this->assertStringStartsWith('url(', $row['image'], 'it is a magnifier picture, not an empty disc');
                $this->assertSame('none', $row['events'], 'a click goes through the sign to the photo');
                $this->assertTrue($row['inside'], 'the sign lies inside the big photo');
                $this->assertTrue($row['hit'], 'the point under the sign is the photo, so a click there is a click on the photo');
                $this->assertLessThanOrEqual($width, $row['scroll'], 'the page does not slide sideways');
                fwrite(STDERR, sprintf("\nP-476 %d px, composite 532x313 in the page: box %dx%d, natural file shown is the derivative %dx%d, painted %dx%d\n", $width, $row['boxW'], $row['boxH'], $row['natW'], $row['natH'], $row['paintedW'], $row['paintedH']));
                $browser->screenshot("p476-sign-{$width}");

                // The click on the sign's place opens the lightbox: the sign does not take the click.
                $browser->script('const r = document.querySelector(".gallery > li.is-active img").getBoundingClientRect(); window.__x = r.right - 26; window.__y = r.bottom - 26;');
                $browser->clickClearOfTheBar('.gallery > li.is-active a')->waitFor('.gallery-lightbox:not([hidden])', 5);
                $browser->waitUsing(5, 100, fn () => $browser->script('return document.querySelector(".gallery-lightbox img").naturalWidth;')[0] > 0);
                foreach ([1, 2, 3] as $n) {
                    $shown = $browser->script('const i = document.querySelector(".gallery-lightbox img"); const r = i.getBoundingClientRect(); return [{nat: i.naturalWidth + "x" + i.naturalHeight, w: Math.round(r.width), h: Math.round(r.height)}];')[0][0];
                    fwrite(STDERR, sprintf("P-476 %d px lightbox, photo %d: file %s shown %dx%d\n", $width, $n, $shown['nat'], $shown['w'], $shown['h']));
                    if ($n === 1) {
                        $this->assertSame('532x313', $shown['nat']);
                        $this->assertLessThanOrEqual(532, $shown['w'], 'the lightbox never makes a file bigger than its own pixels');
                    }
                    $browser->click('.gallery-lightbox__next');
                    $browser->waitUsing(5, 100, fn () => $browser->script('return document.querySelector(".gallery-lightbox img").naturalWidth;')[0] > 0);
                }
                $browser->screenshot("p476-lightbox-{$width}");
                $browser->click('.gallery-lightbox__close')->waitUntilMissing('.gallery-lightbox:not([hidden])', 5);

                // The other two files in the big place, to measure the box (a click on a thumbnail swaps it in).
                foreach ([2, 3] as $n) {
                    $browser->clickClearOfTheBar(".gallery > li:nth-child($n) a");
                    $browser->waitUsing(5, 100, fn () => $browser->script('return document.querySelector(".gallery > li.is-active img").naturalWidth;')[0] > 0);
                    $row = $browser->script(self::READ)[0][0];
                    $this->assertSame('""', $row['content'], 'the sign follows the photo that is big now');
                    $this->assertTrue($row['inside'] && $row['hit']);
                    fwrite(STDERR, sprintf("P-476 %d px page, photo %d: box %dx%d, file shown %dx%d, painted %dx%d\n", $width, $n, $row['boxW'], $row['boxH'], $row['natW'], $row['natH'], $row['paintedW'], $row['paintedH']));
                }
            }
        });
    }

    public function test_the_sign_is_not_on_a_thumbnail(): void
    {
        $product = $this->product('p476-thumbs');
        $this->photo($product, 1, 750, 562);
        $this->photo($product, 2, 750, 562);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit($this->page('p476-thumbs'))->assertPresent('.gallery > li:nth-child(2)');
            $content = $browser->script('return getComputedStyle(document.querySelector(".gallery > li:not(.is-active) a"), "::after").content;')[0];
            $this->assertContains($content, ['none', 'normal'], 'only the big photo enlarges on a click; a thumbnail is swapped in');
        });
    }
}
