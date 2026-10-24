<?php

namespace Tests\Browser;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\RentalTariff;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesAMenuFixture;
use Tests\DuskTestCase;

/**
 * P-446: the product page in a real Chrome. tests/Feature/Sites/ProductPageTest reads the HTML; what a visitor
 * can DO with it - enlarge a photo, read the price without scrolling for it - is only visible here.
 *
 * The photos are real files (drawn with GD, with their derivatives made by the same service the importer uses),
 * because a broken <img> has no size and the claims about size would mean nothing. They are removed afterwards.
 * Four claims: a click on a thumbnail makes that photo the big one; a click on the big one opens a larger file in a
 * lightbox that Esc closes; a product with one photo is that photo alone, with no empty strip of thumbnails; the
 * 14-tier tariff at 375 px is a handful of lines and the page does not slide sideways.
 */
class ProductCardTest extends DuskTestCase
{
    use CreatesAMenuFixture;

    private const DIR = 'catalogue/p446-browser';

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

    /** One JPEG of 750 x 562, the shape of the real data (an original beside -160 and -400 derivatives, none wider than 400): a flat colour, a diagonal and the number, so two photos never look alike. */
    private function photo(CatalogueProduct $product, int $sort): void
    {
        $colours = [[203, 224, 196], [214, 205, 232], [240, 215, 180], [180, 214, 230], [232, 190, 190], [200, 200, 200]];
        [$r, $g, $b] = $colours[($sort - 1) % count($colours)];
        $canvas = imagecreatetruecolor(750, 562);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, $r, $g, $b));
        imagesetthickness($canvas, 12);
        imageline($canvas, 0, 562, 750, 0, imagecolorallocate($canvas, 60, 60, 60));
        imagefilledrectangle($canvas, 280, 180, 470, 380, imagecolorallocate($canvas, 255, 255, 255));
        imagestring($canvas, 5, 370, 275, (string) $sort, imagecolorallocate($canvas, 0, 0, 0));

        $path = self::DIR."/{$product->slug}-{$sort}.jpg";
        ob_start();
        imagejpeg($canvas, null, 80);
        Storage::disk('public')->put($path, (string) ob_get_clean());
        imagedestroy($canvas);

        CatalogueImage::create([
            'catalogue_product_id' => $product->id, 'path' => $path, 'original_filename' => basename($path), 'ext' => 'jpg',
            'width' => 750, 'height' => 562, 'sort' => $sort,
        ]);
        app(ImageDerivativeService::class)->generate($path);
    }

    private function productWithPhotos(string $slug, int $count, int $tiers = 0): CatalogueProduct
    {
        $product = $this->product($slug);
        foreach (range(1, $count) as $sort) {
            $this->photo($product, $sort);
        }
        if ($tiers > 0) {
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => $tiers]);
            foreach (range(1, $tiers) as $day) {
                $tariff->tiers()->create(['day' => $day, 'price' => 100 + $day * 40]);
            }
        }

        return $product;
    }

    /**
     * P-450: the product as the real page has it. P-446's fixture was bare (photos and a tariff), so "the price is on the first
     * screen" was true of a page nobody visits: the owner measured the real one at 1075 px with 28 photos while this test was green.
     * What stands between the photos and the price on a real page: the deposit (3 lines), the used price, the "buy used" button, the tags,
     * the short text. All of them are here, and the test asserts they are PRESENT on the page it measures.
     *
     * The tags are the 8 of the owner's own product (chekhol-na-kolesikakh-...-freeride), with its real names. That is the MAXIMUM in the
     * catalogue, not a typical product (measured 2026-10-24 on the dev data, all 198 products: 0 tags 70, 1 tag 34, 2 tags 67, 3 tags 22,
     * 4 tags 2, 5 tags 2, 8 tags 1), so this fixture is the hardest case on purpose: if the price is on the first screen here,
     * it is there for every product. The summary is that product's too (100 characters).
     */
    private const TAGS = [
        'чохол для лижів', 'чохол на коліщатках для сноуборду', 'чохол для сноуборду на колесах', 'чохол для лиж на колесах',
        'чохол на коліщатках на прокат', 'чохол для лиж на прокат', 'чохол в оренду', 'чохол для сноуборду в оренду',
    ];

    private function realProduct(string $slug, int $photos, int $tags = 8): CatalogueProduct
    {
        $product = $this->productWithPhotos($slug, $photos, tiers: 14);
        $product->translations()->where('locale', 'uk')->update(['name' => 'Оренда чохла для сноуборду або лиж Travel Extreme FreeRide']);
        $product->translations()->where('locale', 'uk')->update([
            'summary' => 'Чохол на коліщатках на прокат для транспортування лиж/сноуборду з черевиками Travel-Extreme FreeRide',
            'description' => '<p>Чохол Travel-Extreme FreeRide вміщує лижі або сноуборд разом з черевиками.</p><p>Колеса і ручка для візка.</p>',
        ]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 7000, 'is_available' => true, 'sort' => 0]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3600, 'is_available' => true, 'sort' => 1]);
        foreach (array_slice(self::TAGS, 0, $tags) as $name) {
            $tag = CatalogueTag::create();
            $tag->translations()->create(['locale' => 'uk', 'name' => $name]);
            $product->tags()->attach($tag->id);
        }

        return $product;
    }

    private function page(string $slug): string
    {
        return 'http://'.config('sites.prokat.host').':8000/product/'.$slug.'/';
    }

    public function test_a_thumbnail_becomes_the_big_photo_and_the_big_photo_opens_a_larger_file(): void
    {
        $this->productWithPhotos('p446-many', 6);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit($this->page('p446-many'))->assertPresent('.gallery > li.is-active');

            $state = fn () => $browser->script(<<<'JS'
                const items = [...document.querySelectorAll('.gallery > li')];
                return [items.map(li => li.classList.contains('is-active')), items.map(li => Math.round(li.querySelector('img').getBoundingClientRect().width)), document.documentElement.scrollWidth];
            JS)[0];

            [$active, $widths, $pageWidth] = $state();
            $this->assertSame([true, false, false, false, false, false], $active, 'the first photo is the big one');
            $this->assertLessThanOrEqual(375, $pageWidth, 'the page does not slide sideways');
            $this->assertGreaterThan(300, $widths[0], 'the big photo fills the narrow screen');
            $this->assertSame([72, 72, 72, 72, 72], array_slice($widths, 1), 'five thumbnails of one size');
            $browser->screenshot('p446-gallery-375-first');

            $browser->click('.gallery > li:nth-child(4) a');
            [$active, $widths] = $state();
            $this->assertSame([false, false, false, true, false, false], $active, 'the clicked thumbnail is the big one now');
            $this->assertGreaterThan(300, $widths[3]);
            $this->assertSame(72, $widths[0], 'and the former big one went back to being a thumbnail');
            $this->assertSame('', $browser->script("return document.querySelector('.gallery-lightbox') ? 'built' : '';")[0], 'a click on a thumbnail opens nothing');
            $browser->screenshot('p446-gallery-375-fourth');

            $href = $browser->attribute('.gallery > li:nth-child(4) a', 'href');
            $browser->waitUsing(5, 100, fn () => $browser->script("return document.querySelector('.gallery > li.is-active img').naturalWidth;")[0] > 0);
            ['natural' => $shownNatural, 'css' => $shownCss] = $browser->script(<<<'JS'
                const big = document.querySelector('.gallery > li.is-active img');
                return [{natural: big.naturalWidth, css: big.getBoundingClientRect().width}];
            JS)[0][0];
            $browser->click('.gallery > li.is-active a')->waitFor('.gallery-lightbox:not([hidden])', 5);
            $browser->screenshot('p446-lightbox-375');
            $browser->waitUsing(5, 100, fn () => $browser->script("return document.querySelector('.gallery-lightbox img').naturalWidth;")[0] > 0);
            ['natural' => $natural, 'src' => $src] = $browser->script(<<<'JS'
                const light = document.querySelector('.gallery-lightbox img');
                return [{natural: light.naturalWidth, src: light.currentSrc}];
            JS)[0][0];
            $this->assertStringEndsWith(parse_url($href, PHP_URL_PATH), parse_url($src, PHP_URL_PATH), 'the lightbox shows the file the link points to');
            $this->assertStringNotContainsString('-400.', $src, 'the original, not a derivative');
            // The aim, not the mechanism: what opens is BIGGER than what the page shows (the widest derivative here is 400 px).
            $this->assertSame(750, $natural);
            $this->assertGreaterThan($shownNatural, $natural, 'the opened picture is wider than the file the page shows');
            $this->assertGreaterThan($shownCss, $natural, 'and wider than the width it is shown at');

            $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::ESCAPE);
            $browser->waitUntilMissing('.gallery-lightbox:not([hidden])', 5);
        });
    }

    public function test_a_product_with_one_photo_is_that_photo_alone(): void
    {
        $this->productWithPhotos('p446-one', 1);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit($this->page('p446-one'))->assertPresent('.gallery.gallery-single');
            [$items, $width, $pageWidth] = $browser->script(<<<'JS'
                return [document.querySelectorAll('.gallery > li').length, Math.round(document.querySelector('.gallery img').getBoundingClientRect().width), document.documentElement.scrollWidth];
            JS)[0];
            $this->assertSame(1, $items);
            $this->assertGreaterThan(300, $width);
            $this->assertLessThanOrEqual(375, $pageWidth);
            $browser->screenshot('p446-gallery-375-single');

            $browser->click('.gallery a')->waitFor('.gallery-lightbox:not([hidden])', 5);
            $this->assertSame(0, $browser->script("return [...document.querySelectorAll('.gallery-lightbox button')].filter(b => b.offsetParent !== null && !/close|Закрити/i.test(b.getAttribute('aria-label'))).length;")[0], 'one photo: no arrows');
            $browser->screenshot('p446-lightbox-375-single');
        });
    }

    public function test_the_fourteen_tier_tariff_is_a_few_lines_at_375_px_not_fourteen(): void
    {
        $this->productWithPhotos('p446-tariff', 2, tiers: 14);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit($this->page('p446-tariff'))->assertPresent('.tariff');

            // The "before": the same markup with the table's own display restored and the old paddings, measured in this very page.
            $measure = <<<'JS'
                const table = document.querySelector('.tariff table');
                const rows = [...table.querySelectorAll('tr')];
                const lines = new Set(rows.map(tr => Math.round(tr.getBoundingClientRect().top))).size;
                return [{rows: rows.length, lines: lines, height: Math.round(table.getBoundingClientRect().height), scroll: document.documentElement.scrollWidth, texts: rows.map(tr => tr.textContent.replace(/\s+/g, ' ').trim())}];
            JS;
            $after = $browser->script($measure)[0][0];

            $browser->script(<<<'JS'
                const style = document.createElement('style');
                style.id = 'p446-before';
                style.textContent = '.tariff table{display:table!important;max-width:420px!important}.tariff tbody{display:table-row-group!important}.tariff tr{display:table-row!important;border:0!important;background:none!important}.tariff th,.tariff td{display:table-cell!important;padding:8px 12px!important;border-bottom:1px solid #eee!important;text-align:left!important;font-size:16px!important;white-space:normal!important}.tariff th[scope=row]{width:40%!important;color:#333!important;font-weight:600!important}';
                document.head.appendChild(style);
            JS);
            $before = $browser->script($measure)[0][0];
            $browser->script("document.getElementById('p446-before').remove();");

            $this->assertSame(15, $before['rows'], '14 tiers and the rate of the next day');
            $this->assertSame($before['texts'], $after['texts'], 'the same numbers in the same order');
            $this->assertSame(15, $before['lines'], 'before: a line per row');
            fwrite(STDERR, sprintf("\nP-446 tariff at 375 px: before %d lines, %d px; after %d lines, %d px\n", $before['lines'], $before['height'], $after['lines'], $after['height']));
            $this->assertLessThanOrEqual(5, $after['lines'], 'after: a few lines');
            $this->assertLessThan($before['height'] / 2, $after['height'], 'and less than half the height');
            $this->assertLessThanOrEqual(375, $after['scroll'], 'the page does not slide sideways for the price');

            $browser->scrollIntoView('.tariff')->screenshot('p446-tariff-375');
            $inside = $browser->script("const r = document.querySelector('.tariff').getBoundingClientRect(); return [r.height < window.innerHeight];")[0][0];
            $this->assertTrue($inside, 'the tariff block is shorter than one 812 px screen (its HEIGHT; how far down the page it starts is the next test)');
        });
    }

    /**
     * P-446, the owner's own criterion: "no scrolling to read a price". That is a DISTANCE from the top of the page, not the
     * height of the block. P-450: measured on the page the owner really opens (realProduct: deposit, used price and its button, the
     * 8 tags of the heaviest product, the short text), at 375 x 812, with 28 photos and with one. The owner's numbers on the real
     * product, taken with this very measure (the bottom of the first price cell): 28 photos 1075 px, one photo 743 px.
     * "Before" for the photos is the same page with the old wall of thumbnails put back by a style.
     */
    public function test_the_price_is_on_the_first_screen_however_many_photos_there_are(): void
    {
        // P-451 (returned 24.10): the frame of the real page is on it too - the bar under the header with the five real roots. Without it this
        // test measured a page 184 px shorter than the one the owner opens, and stayed green over a price pushed below the fold.
        $this->realCatalogue();
        $this->realProduct('p450-many28', 28);
        $this->realProduct('p450-single', 1, tags: 0);
        $this->realProduct('p450-single8', 1);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            // The distance of the first price (the first tier's amount) from the top of the DOCUMENT, and the bottom of it: the number a person scrolls to.
            $price = <<<'JS'
                const cell = document.querySelector('.tariff td');
                const r = cell.getBoundingClientRect();
                return [{top: Math.round(r.top + window.scrollY), bottom: Math.round(r.bottom + window.scrollY), scroll: document.documentElement.scrollWidth, strip: Math.round(document.querySelector('.gallery').getBoundingClientRect().height),
                    tags: document.querySelectorAll('.tags a').length, hasDeposit: !!document.querySelector('.deposit'), hasUsed: !!document.querySelector('.used'), hasBuy: !!document.querySelector('.buy-used button'), hasSummary: !!document.querySelector('.product-summary'), hasDescription: !!document.querySelector('.product-description'),
                    barLinks: document.querySelectorAll('.catalogue-bar a').length, barHeight: Math.round(document.querySelector('.catalogue-bar').getBoundingClientRect().height), h1Top: Math.round(document.querySelector('h1').getBoundingClientRect().top + window.scrollY),
                    blocks: Object.fromEntries(['h1', '.gallery', '.deposit', '.used', '.buy-used', '.tags', '.product-summary', '.tariff h2', '.tariff td', '.calculator'].map(q => { const e = document.querySelector(q); if (!e) { return [q, null]; } const b = e.getBoundingClientRect(); return [q, Math.round(b.top + window.scrollY) + '-' + Math.round(b.bottom + window.scrollY)]; }))}];
            JS;

            $browser->visit($this->page('p450-single'))->assertPresent('.tariff td');
            $single = $browser->script($price)[0][0];
            $browser->screenshot('p450-price-375-1photo');

            $browser->visit($this->page('p450-single8'))->assertPresent('.tariff td');
            $single8 = $browser->script($price)[0][0];

            $browser->visit($this->page('p450-many28'))->assertPresent('.tariff td');
            $after = $browser->script($price)[0][0];
            $browser->screenshot('p450-price-375-28photos-top');

            // P-451 (returned 24.10): the same page with the bar taken out by a style - what the bar costs, measured in the very page it is on.
            $browser->script("const bare = document.createElement('style'); bare.id = 'p451-bare'; bare.textContent = '.catalogue-bar{display:none!important}'; document.head.appendChild(bare);");
            $withoutBar = $browser->script($price)[0][0];
            $browser->script("document.getElementById('p451-bare').remove();");

            $browser->script(<<<'JS'
                const style = document.createElement('style');
                style.id = 'p446-wall';
                style.textContent = '.gallery{display:flex!important;flex-wrap:wrap!important;overflow:visible!important;container-type:normal!important}.gallery>li{flex:0 0 72px!important;grid-row:auto!important}.gallery>li.is-active{flex:0 0 100%!important;position:static!important;width:auto!important;order:-1!important}';
                document.head.appendChild(style);
            JS);
            $before = $browser->script($price)[0][0];
            $browser->script("document.getElementById('p446-wall').remove();");

            fwrite(STDERR, sprintf("\nP-450 price at 375 px: 28 photos with the wall %d px, now top %d / bottom %d px (list %d px); one photo, no tags: top %d / bottom %d px; one photo, 8 tags: bottom %d px\n", $before['bottom'], $after['top'], $after['bottom'], $after['strip'], $single['top'], $single['bottom'], $single8['bottom']));

            $this->assertSame(0, $single['tags']);
            fwrite(STDERR, 'P-450 blocks (top-bottom, px from the top of the document), 28 photos: '.json_encode($after['blocks'], JSON_UNESCAPED_UNICODE).PHP_EOL.'P-450 blocks, one photo, no tags: '.json_encode($single['blocks'], JSON_UNESCAPED_UNICODE).PHP_EOL);
            foreach ([$single, $single8, $after] as $page) {
                $this->assertSame($page === $single ? 0 : 8, $page['tags'], 'the fixture is the real page: its tags are on it');
                $this->assertGreaterThanOrEqual(1, $page['barLinks'], 'the fixture is the real page: the catalogue bar is on it');
                $this->assertTrue($page['hasDeposit'] && $page['hasUsed'] && $page['hasBuy'] && $page['hasSummary'] && $page['hasDescription'], 'the fixture is the real page: deposit, used price, the buy button, the short text and the description are on it');
            }
            fwrite(STDERR, sprintf("P-451 frame at 375 px: the bar %d px high with %d links; 28 photos: the title at %d px (%d without the bar), the price bottom at %d px (%d without the bar)\n", $after['barHeight'], $after['barLinks'], $after['h1Top'], $withoutBar['h1Top'], $after['bottom'], $withoutBar['bottom']));
            $this->assertGreaterThan(1000, $before['bottom'], 'the check is real: with the wall of thumbnails the price is far below the first screen');
            $this->assertLessThanOrEqual(375, $after['scroll'], 'the page does not slide sideways');
            // P-451 (returned 24.10): the bar is on the page now, and what it may cost is a claim of its own. It is ONE row: the five real roots
            // wrapped onto five lines (228 px, the price at 1022) when the menu first came, and this test did not see it because it drew no menu.
            $this->assertLessThanOrEqual(40, $after['barHeight'], 'the bar is one row on a phone, not one line per root');
            $this->assertLessThanOrEqual(40, $after['bottom'] - $withoutBar['bottom'], 'the bar moves the price down by one row and no more');
            $this->assertLessThanOrEqual(40, $after['h1Top'] - $withoutBar['h1Top'], 'and the title of the page too (the owner measured +184 on the live page)');
            // The 812 px of the 28-photo page is kept for the page WITHOUT the bar, as P-450 set it. With the bar the total is not under 812 any more: the
            // header of P-452 (a taller mark) took 33 px of the margin P-450 had (761 -> 794) and the one row of the bar is more than the 18 px that was left.
            // DECIDED by the owner 2026-10-24, after the measurement: the 831 px of a 28-photo page is accepted, and the header is NOT to be cut any further
            // to win those 19 px. So this pair of claims is the settled state, not a gap waiting to be closed: the page itself stays under 812, and the bar
            // above it may cost one row and no more. Do not "tighten" it back to a single total without the owner.
            $this->assertLessThan(812, $withoutBar['bottom'], '28 photos: the price is read on the first 812 px screen, no scrolling for it - the page itself, without the bar');
            $this->assertLessThan(812, $single['bottom'], 'one photo: the same');
            $this->assertLessThan(812, $single8['bottom'], 'one photo with the heaviest set of tags: the same');
            $this->assertLessThanOrEqual(743, $single['bottom'], 'one photo: no further down than the owner measured (743 px)');
            $this->assertLessThanOrEqual($single['top'] + 150, $after['top'], '28 photos cost one row of thumbnails, not seven');
        });
    }
}
