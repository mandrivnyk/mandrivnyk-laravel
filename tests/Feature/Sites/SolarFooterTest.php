<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Sites\Support\BrandMark;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-619, after the owner's review of 04.11. The foot of the page was the last piece still wearing the OLD
 * site: it printed `BrandMark::current()` - the live site's raster mark (P-548) - while the header above it
 * already carried the mark the designer drew for this theme. That was finding 2 of the 03.11 review; it was
 * put right in the header and missed here, so one page showed two different marks and the lower one was the
 * one being replaced. A shop has one mark, and on a page of this theme it is the theme's.
 *
 * The second claim is the other half of the same review: the footer had a background of its OWN - the kit's
 * `url(mountains.svg) center bottom/cover` - and `cover` on a strip that short shows the bottom third of a
 * drawing 1600 x 500, where both paths are filled solid. Two big flat shapes, not mountains. The page draws
 * ONE silhouette, `.sn`'s, and the footer draws none; what a real Chrome computes is SolarHomeTest.
 *
 * The footer is the FRAME's, so the pages are read as pages that wear the frame, not as subjects of their own.
 */
class SolarFooterTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function footer(string $path): string
    {
        $html = $this->get($this->at($path))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<footer class="sn-footer">(.*?)</footer>~s', $html, $m), "{$path} has the theme's footer");

        return $m[1];
    }

    public function test_the_footer_carries_the_mark_of_the_theme_and_leads_home(): void
    {
        $this->category('solar-footer', true, 'Намети', 'Палатки');

        // A shop that has never been touched already HAS a mark: the live site's own ships with the row.
        $this->assertNotNull(BrandMark::current(), 'the setting that used to be printed here is not empty');

        foreach (['uk' => '', 'ru' => '/ru'] as $locale => $prefix) {
            // P-629: the home wears v3 now and has the four-column footer of that kit. What is held here is
            // the footer of the SOLAR theme of P-619, and the category still wears it - until P-630 carries
            // v3 there too, at which point these claims move with it or go.
            foreach ([$prefix.'/category/solar-footer/'] as $path) {
                $footer = $this->footer($path);

                $this->assertSame(1, preg_match(
                    '~<a href="'.preg_quote($prefix.'/', '~').'"><img class="brand-mark" src="/images/solar/logo\.svg" width="390" height="80" alt="Mandrivnyk - Мандрівник Київ"></a>~',
                    $footer
                ), "{$locale} {$path}: the theme's own mark, leading home");

                $this->assertStringNotContainsString('mandrivnyk-mark', $footer, 'the live site\'s raster mark stands at the foot of a redesigned page');
                $this->assertStringNotContainsString('brand-mark--set', $footer);
            }
        }
    }

    public function test_the_uploaded_mark_of_the_setting_never_reaches_this_footer(): void
    {
        $this->category('solar-footer', true, 'Намети', 'Палатки');
        $row = RentalShopSetting::fetch();
        $row->brand_mark = 'brand/own-mark.png';
        $row->save();

        $footer = $this->footer('/category/solar-footer/');
        $this->assertStringNotContainsString('own-mark.png', $footer, 'the theme prints its own mark whatever the setting holds');
        $this->assertStringContainsString('/images/solar/logo.svg', $footer);
    }

    public function test_the_footer_of_the_theme_has_no_silhouette_of_its_own(): void
    {
        // The comments of this stylesheet quote the rules they explain - including the one dropped here - so
        // what is counted is the RULES.
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(public_path('css/storefront.css')));

        $this->assertSame(1, preg_match('~\.sn-footer\{([^}]*)\}~', $css, $m), 'the footer of the theme is styled once');
        $this->assertStringNotContainsString('background', $m[1], 'the footer paints a second silhouette: cover turns the drawing into flat shapes');

        // And the page still draws the one the design shows, at the top, once.
        $this->assertSame(1, preg_match('~\.sn\{[^}]*background:var\(--paper\) url\(\'/images/solar/mountains\.svg\'\) center 120px/1920px auto no-repeat\}~', $css), 'the one silhouette of the theme');
        $this->assertSame(1, preg_match_all('~url\(\'/images/solar/mountains\.svg\'\)~', $css), 'the drawing is asked for once in the whole stylesheet');
    }
}
