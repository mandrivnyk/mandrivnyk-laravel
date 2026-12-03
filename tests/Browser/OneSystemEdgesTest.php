<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-630, the owner's measurements of 06.11 - the SAME defect twice, and that is why there is a test for it
 * now instead of a third round.
 *
 * Round two: the chrome of the inner pages came out at 1136 px against the 1280 of the content beside it,
 * because the header and the footer drew their own `.container` inside an already padded box.
 * Round three: the chrome was 1280 and the content 1216 - `.sn-container` was a 1280 box with 32 px of
 * padding, so the catalogue began 32 px inside the header above it and the products ended 32 px short of
 * the footer below them. Both times a reader sees one thing: a site that changes its width when you walk
 * from the home page into it.
 *
 * Neither round could be caught by reading the stylesheet: both widths were written correctly, in two
 * formulas that computed to different numbers. What is asked here is the only thing that matters - the
 * EDGES of the three bands, measured in a browser, on the widths the owner looked at (1600 and 1920) and
 * on the frame's own (1280), and on each of the four pages of the system.
 *
 * The second claim is his too: the side catalogue was 235 px and the names of the groups wrapped in it.
 */
class OneSystemEdgesTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    /** The two the owner measured, and the width of the frame itself - where the gutters start to bite. */
    private const WIDTHS = [1920, 1600, 1280];

    private const READ = <<<'JS'
        const box = sel => { const el = document.querySelector(sel); if (!el) { return null; } const r = el.getBoundingClientRect(); return {left: Math.round(r.left), right: Math.round(r.right), width: Math.round(r.width)}; };
        return [{
            header: box('.header-main.container'),
            nav: box('.navigation.container'),
            footer: box('.footer-main.container'),
            // The home page is laid out by the v3 frame itself and its content band is `main`; the three
            // inner pages wear the older wrapper, whose band is `.sn-container`. Same band, two names.
            content: box('.sn-container') || box('main.container'),
            layout: box('.ct-layout'),
            sidebar: box('.ct-sidebar'),
            main: box('#main'),
            scroll: document.documentElement.scrollWidth,
            viewport: window.innerWidth,
        }];
    JS;

    public function test_the_header_the_content_and_the_footer_stand_on_one_pair_of_edges_on_every_page(): void
    {
        $category = $this->category('edges-cat', uk: 'Намети', ru: 'Палатки');
        $product = $this->product('edges-prod', uk: 'Намет туристичний', ru: 'Палатка туристическая');
        // ADR 0016: the canonical category has to be one of the product's own, so it is attached first.
        $category->products()->attach($product->id, ['sort' => 1]);
        $product->update(['catalogue_category_id' => $category->id]);

        $pages = [
            'home' => '/',
            'category' => '/category/edges-cat/',
            'product' => '/product/edges-prod/',
            'cart' => '/cart/',
        ];

        $this->browse(function (Browser $browser) use ($pages) {
            foreach (self::WIDTHS as $width) {
                $this->viewport($browser, $width, 950);

                foreach ($pages as $name => $path) {
                    $browser->visit('http://'.config('sites.prokat.host').':8000'.$path)->assertPresent('.header-main.container');
                    $seen = $browser->script(self::READ)[0][0];
                    fwrite(STDERR, "\nP-630 {$width} {$name}: ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");

                    $this->assertSame($width, $seen['viewport']);
                    $this->assertLessThanOrEqual($width, $seen['scroll'], "{$width} {$name}: the page does not slide sideways");

                    // The three bands, by their OUTER edges. A pixel of tolerance and no more: these are the
                    // same number computed by the same formula, so anything else means two formulas again.
                    foreach (['nav', 'footer', 'content'] as $band) {
                        $this->assertLessThanOrEqual(1, abs($seen[$band]['left'] - $seen['header']['left']), "{$width} {$name}: the left edge of {$band} is the header's");
                        $this->assertLessThanOrEqual(1, abs($seen[$band]['right'] - $seen['header']['right']), "{$width} {$name}: the right edge of {$band} is the header's");
                    }

                    // And where a page puts a block BESIDE its content, that block starts on the same edge:
                    // this is what the owner saw - the catalogue sunk 32 px inside the header above it.
                    if ($seen['sidebar'] !== null) {
                        $this->assertLessThanOrEqual(1, abs($seen['sidebar']['left'] - $seen['header']['left']), "{$width} {$name}: the side catalogue starts where the header does");
                        $this->assertLessThanOrEqual(1, abs($seen['main']['right'] - $seen['footer']['right']), "{$width} {$name}: the content ends where the footer does");
                        $this->assertGreaterThanOrEqual(290, $seen['sidebar']['width'], "{$width} {$name}: the side catalogue is the 300 px the owner asked for, not the 235 it was");
                    }
                }
            }
        });
    }

    /**
     * P-630, the owner's review of 06.11 (round four): the first row of an inner page reads as two blocks
     * that start at different heights - the cream box of «Каталог» on the left and the breadcrumbs on the
     * right. The claim then was about the LINES: the label inside the box sits lower than the box's own
     * top, because the box is taller than one line and centres its text, so the trail was lowered to meet
     * that label.
     *
     * P-648 (the owner, 03.12) replaces that aim with his new one: the top of the breadcrumbs stands on
     * the top EDGE of the catalogue frame. The two cannot both hold - a trail aligned to the frame's edge
     * is necessarily above the label centred inside it - and his review of 03.12 is the later word, so
     * this test now measures the edge. The old claim is not merely dropped: the distance to the label is
     * printed on every run, so what the change cost is on the record.
     */
    public function test_the_breadcrumbs_start_on_the_top_edge_of_the_catalogue_frame(): void
    {
        $category = $this->category('row-cat', uk: 'Намети', ru: 'Палатки');
        $product = $this->product('row-prod', uk: 'Намет туристичний', ru: 'Палатка туристическая');
        $category->products()->attach($product->id, ['sort' => 1]);
        $product->update(['catalogue_category_id' => $category->id]);

        $read = <<<'JS'
            const line = el => { if (!el) { return null; } const r = document.createRange(); r.selectNodeContents(el); const b = r.getClientRects()[0]; return b ? {top: Math.round(b.top), bottom: Math.round(b.bottom), middle: Math.round((b.top + b.bottom) / 2)} : null; };
            const box = sel => { const el = document.querySelector(sel); if (!el) { return null; } const r = el.getBoundingClientRect(); return {top: Math.round(r.top), bottom: Math.round(r.bottom)}; };
            return [{
                catalogueBox: box('.ct-catalog > summary'),
                catalogueLine: line(document.querySelector('.ct-catalog > summary')),
                frameBox: box('.ct-catalog'),
                trailBox: box('.trail'),
                trailLine: line(document.querySelector('.trail li')),
                firstCrumb: box('.trail li'),
            }];
        JS;

        $this->browse(function (Browser $browser) use ($read) {
            foreach ([1920, 1600] as $width) {
                $this->viewport($browser, $width, 950);

                foreach (['category' => '/category/row-cat/', 'product' => '/product/row-prod/'] as $name => $path) {
                    $browser->visit('http://'.config('sites.prokat.host').':8000'.$path)->assertPresent('.ct-catalog > summary');
                    $seen = $browser->script($read)[0][0];
                    fwrite(STDERR, "\nP-648 row {$width} {$name}: ".json_encode($seen)."\n");

                    $this->assertNotNull($seen['trailLine'], "{$width} {$name}: the breadcrumbs are on the page");
                    $this->assertLessThanOrEqual(2, abs($seen['frameBox']['top'] - $seen['firstCrumb']['top']), "{$width} {$name}: the top of the breadcrumbs is the top edge of the catalogue frame (P-648)");
                    $this->assertLessThan($seen['catalogueLine']['middle'], $seen['trailLine']['middle'], "{$width} {$name}: so the trail now reads ABOVE the label centred in the frame, which is what the owner asked for");
                }
            }
        });
    }
}
