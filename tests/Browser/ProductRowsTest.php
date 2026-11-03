<?php

namespace Tests\Browser;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-470: a category is a list of ROWS. tests/Feature/Sites/CategoryPageTest reads the markup; what only a browser measures is that the
 * picture stands beside the name and not above it, that the three chips stand in ONE line, that the page does not slide sideways on a
 * phone, and that the chip is the very cell of the product page (the same computed border, radius and ground) and not a second drawing.
 *
 * Five rows, as the real data has them: the longest name with a photo, a product without a weight, one with only a day rate, one with no
 * tariff at all (the sentence with the phone). The photos are real files, removed afterwards.
 */
class ProductRowsTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const DIR = 'catalogue/p470-browser';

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

    private function photo(string $slug): void
    {
        $canvas = imagecreatetruecolor(750, 441);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 203, 224, 196));
        imagesetthickness($canvas, 12);
        imageline($canvas, 0, 441, 750, 0, imagecolorallocate($canvas, 60, 60, 60));
        $path = self::DIR."/{$slug}.jpg";
        ob_start();
        imagejpeg($canvas, null, 80);
        Storage::disk('public')->put($path, (string) ob_get_clean());
        imagedestroy($canvas);
        $product = CatalogueProduct::where('slug', $slug)->firstOrFail();
        CatalogueImage::create(['catalogue_product_id' => $product->id, 'path' => $path, 'original_filename' => basename($path), 'ext' => 'jpg', 'width' => 750, 'height' => 441, 'sort' => 1]);
        app(ImageDerivativeService::class)->generate($path);
    }

    private function rows(): void
    {
        $category = $this->category('p470-tents', uk: 'Прокат наметів');
        $weight = CatalogueAttribute::create(['code' => 'ves', 'value_type' => 'dimension.weight', 'unit' => 'kg', 'status' => 'public', 'sort' => 0]);
        $sheet = [
            'p470-long' => ['Намет трисезонний туристичний чотиримісний з двома тамбурами та захисною спідницею Terra Incognita Pharaon 4 Alu', '3.74', [2 => 390, 5 => 600, 10 => 1150]],
            'p470-light' => ['Намет Tramp Lite', '2.01', [2 => 250, 5 => 400, 10 => 640]],
            'p470-noweight' => ['Намет без ваги', null, [2 => 300, 5 => 450, 10 => 800]],
            'p470-day' => ['Намет лише за добу', '1.2', [5 => 120]],
            'p470-notariff' => ['Намет без тарифу', '4.4', []],
        ];
        $n = 0;
        foreach ($sheet as $slug => [$name, $kg, $tiers]) {
            $product = $this->product($slug, uk: $name);
            $category->products()->attach($product->id, ['sort' => $n++]);
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 7000, 'is_available' => true, 'sort' => 0]);
            if ($tiers !== []) {
                $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
                foreach ($tiers as $day => $price) {
                    $tariff->tiers()->create(['day' => $day, 'price' => $price]);
                }
            }
            if ($kg !== null) {
                $option = CatalogueAttributeValueOption::create(['catalogue_attribute_id' => $weight->id, 'value' => "{$kg} kg", 'value_numeric' => $kg, 'unit' => 'kg']);
                CatalogueAttributeValue::create(['catalogue_product_id' => $product->id, 'catalogue_attribute_id' => $weight->id, 'catalogue_attribute_value_option_id' => $option->id, 'sort' => 0]);
            }
            $this->photo($slug);
        }
    }

    private const READ = <<<'JS'
        const rect = e => { const r = e.getBoundingClientRect(); return {top: Math.round(r.top), bottom: Math.round(r.bottom), left: Math.round(r.left), right: Math.round(r.right), width: Math.round(r.width), height: Math.round(r.height)}; };
        const rows = [...document.querySelectorAll('ul.products > li')].map(li => {
            const chips = [...li.querySelectorAll('.tariff--row tr')];
            const pic = li.querySelector('picture img');
            const name = li.querySelector(':scope > a > span');
            const button = li.querySelector('a.btn');
            const box = rect(li);
            const css = getComputedStyle(li);
            return {
                inner: Math.round(box.width - parseFloat(css.paddingLeft) - parseFloat(css.paddingRight) - parseFloat(css.borderLeftWidth) - parseFloat(css.borderRightWidth)),
                slug: li.querySelector(':scope > a').getAttribute('href'),
                box: box,
                picture: rect(pic), name: rect(name), button: button ? rect(button) : null,
                chips: chips.map(rect),
                chipTops: [...new Set(chips.map(c => Math.round(c.getBoundingClientRect().top)))].length,
                weight: li.querySelector('.row-weight') ? li.querySelector('.row-weight').textContent.trim() : null,
                chipStyle: chips[0] ? (s => s.borderTopColor + '|' + s.borderTopLeftRadius + '|' + s.backgroundColor)(getComputedStyle(chips[0])) : null,
                inside: [pic, name, button, ...chips].filter(Boolean).every(e => e.getBoundingClientRect().right <= li.getBoundingClientRect().right + 0.5 && e.getBoundingClientRect().left >= li.getBoundingClientRect().left - 0.5),
            };
        });
        return [{rows: rows, scroll: document.documentElement.scrollWidth, viewport: window.innerWidth, buttons: document.querySelectorAll('ul.products a.btn').length}];
    JS;

    public function test_a_row_has_the_picture_beside_the_name_three_chips_in_one_line_and_a_button_and_a_phone_does_not_slide_sideways(): void
    {
        $this->rows();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/p470-tents/')->assertPresent('ul.products');
            $browser->screenshot('p470-rows-1280');
            $wide = $browser->script(self::READ)[0][0];

            $this->assertCount(5, $wide['rows']);
            $this->assertSame(5, $wide['buttons'], 'a button in every row, the one without a tariff too');
            foreach ($wide['rows'] as $row) {
                $this->assertTrue($row['inside'], $row['slug'].': nothing sticks out of its row at 1280');
                $this->assertGreaterThan($row['picture']['right'] - 1, $row['name']['left'], $row['slug'].': the name is BESIDE the picture, not under it');
                $this->assertLessThan($row['picture']['top'] + 40, $row['name']['top'], $row['slug'].': and at the top of it');
                $this->assertLessThanOrEqual(1, $row['chipTops'], $row['slug'].': the chips stand in one line');
                $this->assertGreaterThan($row['picture']['right'] - 1, $row['button']['left'], $row['slug'].': the button is on the right of the picture');
                // P-475: the photo takes HALF of the row's inner width (not the old 200 px) and its box is the photo's own - 750x441 is 1.70:1, so 417 wide is 245 high, not a 417 square.
                $this->assertEqualsWithDelta($row['inner'] / 2, $row['picture']['width'], 1.5, $row['slug'].': the photo is half of the row');
                $this->assertGreaterThan(400, $row['picture']['width'], $row['slug'].': and that is more than the old 200 px');
                $this->assertEqualsWithDelta($row['picture']['width'] / (750 / 441), $row['picture']['height'], 1.5, $row['slug'].': the box is the photo\'s own shape, no empty square under it');
            }
            $this->assertSame([3, 3, 3, 1, 0], array_map(fn ($r) => count($r['chips']), [$wide['rows'][0], $wide['rows'][1], $wide['rows'][2], $wide['rows'][3], $wide['rows'][4]]));
            $this->assertSame('Вага: 3,74 кг', $wide['rows'][0]['weight']);
            $this->assertStringStartsNotWith('Вага', (string) $wide['rows'][2]['weight'], 'no weight, no line');
            $this->assertSame(1, count(array_unique(array_filter(array_column($wide['rows'], 'chipStyle')))), 'every chip is drawn the same');

            // P-475: between the phone layout and the full frame the half of the row would leave the text under the three chips' width (they wrapped in two lines at 900 and 700).
            foreach ([700, 900] as $width) {
                $this->viewport($browser, $width, 900);
                $browser->visit('http://'.config('sites.prokat.host').':8000/category/p470-tents/')->assertPresent('ul.products');
                foreach ($browser->script(self::READ)[0][0]['rows'] as $row) {
                    $this->assertLessThanOrEqual(1, $row['chipTops'], $row['slug'].": the chips stand in one line at {$width}");
                    $this->assertGreaterThan(200, $row['picture']['width'], $row['slug'].": the photo is still bigger than the old 200 px at {$width}");
                }
            }
            $this->viewport($browser, 375, 812);
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/p470-tents/')->assertPresent('ul.products');
            $browser->screenshot('p470-rows-375');
            // P-620: the category page wears the solar theme and is LONGER, so at 375 px the lower rows start
            // well below the fold - and their photos carry `loading="lazy"` (the picture component's default).
            // An image that has not loaded has a width and NO height, which reads here as «an empty square».
            // The page is walked to its foot first, as a visitor walks it, and every row's photo is awaited.
            // A JUMP to the foot is not a walk: an image that never came near the window on the way is still
            // not asked for, so the page is passed in steps, as a thumb passes it.
            $tall = (int) $browser->script('return document.body.scrollHeight;')[0];
            for ($y = 0; $y <= $tall; $y += 400) {
                $browser->script("window.scrollTo(0, {$y});");
            }
            $browser->waitUntil('[...document.querySelectorAll("ul.products picture img")].every(i => i.complete && i.naturalWidth > 0)', 10);
            $browser->script('window.scrollTo(0, 0);');
            $browser->pause(200);
            $narrow = $browser->script(self::READ)[0][0];
            $this->assertLessThanOrEqual(375, $narrow['scroll'], 'the page does not slide sideways on a phone');
            foreach ($narrow['rows'] as $row) {
                $this->assertTrue($row['inside'], $row['slug'].': nothing sticks out of its row at 375');
                $this->assertLessThanOrEqual(1, $row['chipTops'], $row['slug'].': three chips still stand in one line at 375');
                // P-475 (owner, 25.10): on a phone the photo is the whole width of the row and the name stands UNDER it (it was a 96 px thumbnail beside the name, P-470).
                $this->assertEqualsWithDelta($row['inner'], $row['picture']['width'], 1.5, $row['slug'].': the photo takes the whole row width on a phone');
                $this->assertGreaterThanOrEqual($row['picture']['bottom'] - 1, $row['name']['top'], $row['slug'].': the name is under the photo on a phone');
                $this->assertEqualsWithDelta($row['picture']['width'] / (750 / 441), $row['picture']['height'], 1.5, $row['slug'].': and no empty square under it');
            }

            $browser->visit('http://'.config('sites.prokat.host').':8000/product/p470-light/');
            $product = $browser->script("const c = document.querySelector('.tariff tr'); const s = getComputedStyle(c); return [s.borderTopColor + '|' + s.borderTopLeftRadius + '|' + s.backgroundColor];")[0][0];
            $this->assertSame($product, $wide['rows'][0]['chipStyle'], 'the chip of a row is the cell of the product page: the same border, radius and ground');
        });
    }

    private const DEPOSIT = <<<'JS'
        return [...document.querySelectorAll('ul.products > li')].map(li => {
            const p = li.querySelector('.row-offer .deposit');
            const range = document.createRange();
            range.selectNodeContents(p);
            const tops = [...new Set([...range.getClientRects()].map(r => Math.round(r.top / 4)))];
            return {column: Math.round(li.querySelector('.row-offer').getBoundingClientRect().width), lines: tops.length, text: p.innerText.replace(/\s+/g, ' ').trim()};
        });
    JS;

    /**
     * P-477: the deposit of a row is three lines with sums. The visual lines are counted from the rects of the text itself: three, not
     * four or five where a line wraps in the text column (397 px at 1280 after P-475, narrower on the way down to a phone).
     */
    public function test_the_deposit_of_a_row_stands_in_exactly_three_lines_at_every_width(): void
    {
        $this->rows();

        $this->browse(function (Browser $browser) {
            foreach ([1280, 900, 700, 375] as $width) {
                $this->viewport($browser, $width, 900);
                $browser->visit('http://'.config('sites.prokat.host').':8000/category/p470-tents/')->assertPresent('ul.products');
                foreach ($browser->script(self::DEPOSIT)[0] as $row) {
                    $this->assertSame(3, $row['lines'], "{$width}: the deposit is three visual lines in a text column of {$row['column']} px");
                    $this->assertStringStartsWith('Застава: 7 000 грн АБО вод. посв. + 3 500 грн АБО закорд. паспорт (біом.) + 3 500 грн', $row['text']);
                }
                fwrite(STDERR, "P-477 {$width}: column ".$browser->script(self::DEPOSIT)[0][0]['column']." px, 3 lines\n");
            }
        });
    }
}
