<?php

namespace Tests\Browser;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesFilterableCategory;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-481: `.subcategories { grid-auto-rows: 1fr }` (P-469) made EVERY row of the grid as high as the tallest button in the WHOLE
 * grid, so ten buttons without a photo were as tall as the two with one (the rucksacks section: 2 with a photo, 10 without).
 * Equality inside one row is not the work of `1fr` - the `li` stretches in its row and the `a` fills the `li` - so the rule is gone
 * and a row is as high as its own tallest button. This asks a real Chrome for the computed pixels, in three places the card names:
 * a row with a photo in all of it (still level), a row without any (low), and a row with a photo in some (level, as high as the photo).
 */
class SectionButtonsWithoutPhotoTest extends DuskTestCase
{
    use CreatesFilterableCategory;
    use CreatesStorefrontRecords;

    /** the rucksacks section of production: two buttons with a photo, then ten without (their own names, shortened to the shape) */
    private const WITH_PHOTO = ['Прокат велорюкзаків', 'Прокат гермомішків'];

    private const DIR = 'catalogue/categories/p481-browser';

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

    /** a real square file with its derivatives: the height of a button with a photo is the photo's, and a broken <img> has none */
    private function photo(int $categoryId): void
    {
        $canvas = imagecreatetruecolor(400, 400);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 203, 224, 196));
        $path = self::DIR."/{$categoryId}.jpg";
        ob_start();
        imagejpeg($canvas, null, 80);
        Storage::disk('public')->put($path, (string) ob_get_clean());
        imagedestroy($canvas);
        CatalogueCategoryImage::create(['catalogue_category_id' => $categoryId, 'path' => $path, 'original_filename' => basename($path), 'ext' => 'jpg', 'size' => 1, 'width' => 400, 'height' => 400, 'source' => 'derivative']);
        app(ImageDerivativeService::class)->generate($path);
    }

    private function page(string $slug, int $photos, int $plain): void
    {
        $parent = $this->category($slug, uk: 'Прокат рюкзаків '.$slug);
        $i = 0;
        foreach (range(1, $photos + $plain) as $n) {
            $child = $this->category("{$slug}-s{$n}", uk: $n <= $photos ? self::WITH_PHOTO[($n - 1) % 2].$n : "Рюкзаки {$n}0л");
            $child->update(['parent_id' => $parent->id, 'sort' => $i++]);
            if ($n <= $photos) {
                $this->photo($child->id);
            }
        }
    }

    private const READ = <<<'JS'
        const items = [...document.querySelectorAll('ul.subcategories > li')];
        const rows = {};
        items.forEach(li => {
            const r = li.getBoundingClientRect();
            const key = Math.round(r.top + window.scrollY);
            (rows[key] = rows[key] || []).push({ h: Math.round(r.height), photo: !!li.querySelector('img') });
        });
        return [{ rows: Object.values(rows), scroll: document.documentElement.scrollWidth }];
    JS;

    /** @return array<int, array{heights: int[], photos: int}> */
    private function measure(Browser $browser, string $slug, int $width, int $height): array
    {
        $this->viewport($browser, $width, $height);
        $browser->visit('http://'.config('sites.prokat.host').":8000/category/{$slug}/")->assertPresent('ul.subcategories');
        $m = $browser->script(self::READ)[0][0];
        $browser->screenshot("p481-{$slug}-{$width}");
        $this->assertLessThanOrEqual($width, $m['scroll'], "the page does not run sideways at {$width} px");

        $rows = array_map(fn ($row) => [
            'heights' => array_column($row, 'h'),
            'photos' => count(array_filter(array_column($row, 'photo'))),
        ], $m['rows']);
        fwrite(STDERR, "\nP-481 {$slug} at {$width} px: ".implode(' / ', array_map(fn ($r) => implode(',', $r['heights']).' ('.$r['photos'].' photo)', $rows))."\n");

        return $rows;
    }

    public function test_a_row_without_a_photo_is_low_and_a_row_with_photos_is_level_at_every_width(): void
    {
        $this->page('p481-mixed', 2, 10);
        $this->page('p481-photos', 4, 0);

        foreach ([[440, 900], [375, 812], [1280, 900]] as [$width, $height]) {
            $this->browse(function (Browser $browser) use ($width, $height) {
                $mixed = $this->measure($browser, 'p481-mixed', $width, $height);
                $photos = $this->measure($browser, 'p481-photos', $width, $height);

                $plainRows = array_filter($mixed, fn ($r) => $r['photos'] === 0);
                $this->assertNotEmpty($plainRows);
                foreach ($plainRows as $row) {
                    foreach ($row['heights'] as $h) {
                        $this->assertLessThanOrEqual(90, $h, 'a button without a photo is as high as its name needs: '.implode(',', $row['heights']));
                    }
                }

                $photoRow = collect($photos)->first(fn ($r) => $r['photos'] === count($r['heights']));
                $this->assertNotNull($photoRow, 'a row with a photo in every button');
                $this->assertGreaterThan(100, min($photoRow['heights']), 'a button with a photo is not squeezed');
                foreach ($photos as $row) {
                    $this->assertLessThanOrEqual(2, max($row['heights']) - min($row['heights']), 'a row with photos stays level: '.implode(',', $row['heights']));
                }

                // the mixed row: the buttons beside a photo are as high as the photo (level), not low
                foreach ($mixed as $row) {
                    $this->assertLessThanOrEqual(2, max($row['heights']) - min($row['heights']), 'any one row is level: '.implode(',', $row['heights']));
                }
                $mixedRow = collect($mixed)->first(fn ($r) => $r['photos'] > 0 && $r['photos'] < count($r['heights']));
                if ($mixedRow !== null) {
                    $this->assertGreaterThan(100, min($mixedRow['heights']), 'a mixed row is as high as its photo');
                }
            });
        }
    }
}
