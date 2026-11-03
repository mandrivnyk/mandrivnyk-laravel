<?php

namespace Tests\Browser;

use App\Modules\Content\Models\StaticPage;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;
use Tests\Feature\Sites\InfoStripTest;

/**
 * P-583: the strip of information pages above the header, in a real Chrome.
 *
 * What only a browser answers: that the strip really stands above the header and inside the frame, and that on a phone
 * it is NOT there - legacy hides it at `hidden-xs`, and eight long names would otherwise eat the first screen, which
 * P-450 keeps for the price of a product. Whether the links are the right ones, in the right order, is a Feature test's
 * question ({@see InfoStripTest}).
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/favourites/` - one that still
 * wears it, needs no fixture and is not rate-limited (the sign-in page is, and twenty guards knocking
 * on it turned the browser suite red with 429s). The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
 */
class InfoLinksTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    /** The pages of the live strip, by the legacy ids the config names. */
    private function infoPages(): void
    {
        foreach ([
            20 => ['faq/', 'Часті питання (FAQ)'],
            6 => ['pravila-prokatu-ta-kompensatsya/', 'Правила прокату та компенсація'],
            2 => ['dostavka-ta-oplata/', 'Доставка і оплата'],
            3 => ['garantya/', 'Гарантія'],
            7 => ['sporyadzhennya-dlya-turizmu-bv/', 'Спорядження для туризму б/в'],
            8 => ['pro-nas/', 'Про нас'],
            1 => ['kontakti/', 'Контакти'],
            22 => ['privacy-policy/', 'Політика конфіденційності та захисту персональних даних'],
        ] as $legacyId => [$slug, $name]) {
            // P-597 (P-599, 02.11): the strip is the OWNER's set now - a page is in it because its own flag says
            // so, not because a config names its legacy id. Without the flag this fixture builds eight pages that
            // exist and are published, and a storefront with no strip and no footer column at all.
            $page = StaticPage::create(['legacy_id' => $legacyId, 'is_published' => true, 'in_info_strip' => true, 'sort' => $legacyId]);
            $page->translations()->create(['locale' => 'uk', 'slug' => $slug, 'name' => $name, 'title' => '', 'content' => '<p>text</p>']);
        }
    }

    public function test_the_strip_stands_above_the_header_inside_the_frame_and_leaves_the_phone_alone(): void
    {
        $this->infoPages();
        $this->product('p583-tent');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 900);
            $browser->visit($this->origin().'/favourites/')->assertVisible('.info-strip');

            [[$stripTop, $headerTop, $stripLeft, $bodyLeft, $stripWidth, $bodyWidth, $links, $page, $viewport]] = $browser->script(<<<'JS'
                const strip = document.querySelector('.info-strip').getBoundingClientRect();
                const header = document.querySelector('body > header').getBoundingClientRect();
                const body = document.body.getBoundingClientRect();
                return [strip.top, header.top, strip.left, body.left, strip.width, body.width,
                    [...document.querySelectorAll('.info-strip a')].filter(a => a.getBoundingClientRect().height > 0).length,
                    document.documentElement.scrollWidth, window.innerWidth];
            JS);

            $this->assertLessThan($headerTop, $stripTop, 'the strip is above the header');
            $this->assertSame($bodyLeft, $stripLeft, 'and inside the frame, not beside it');
            $this->assertSame($bodyWidth, $stripWidth, 'it spans the frame, as the bar does');
            $this->assertSame(8, $links, 'all eight links are really drawn');
            $this->assertLessThanOrEqual($viewport, $page, 'the strip pushed the page sideways');
            $browser->screenshot('p583-strip-1600');

            // The phone: production hides this strip (`hidden-xs`), and so do we - the links live in the footer there.
            $this->viewport($browser, 375, 812);
            $browser->visit($this->origin().'/favourites/')->assertMissing('.info-strip a');
            [[$shown, $pageWidth, $phoneViewport]] = $browser->script(<<<'JS'
                return [getComputedStyle(document.querySelector('.info-strip')).display,
                    document.documentElement.scrollWidth, window.innerWidth];
            JS);
            $this->assertSame('none', $shown, 'the strip is not shown on a phone');
            $this->assertLessThanOrEqual($phoneViewport, $pageWidth, 'and nothing of it pushes the page sideways');
            $browser->screenshot('p583-strip-375');
        });
    }

    /**
     * P-584: the footer's two columns, and the one shape that fits a phone. Only a browser can say that the columns
     * really stand side by side on a wide screen and one under the other on a narrow one - a stylesheet can only be
     * read - and that nothing of it pushes the page sideways at 375 px.
     */
    public function test_the_footer_is_two_columns_wide_and_one_column_on_a_phone(): void
    {
        $this->infoPages();
        $this->product('p584-tent');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 900);
            $browser->visit($this->origin().'/favourites/')->assertVisible('footer .footer-pages')->assertVisible('footer .footer-contacts');

            [[$pages, $contacts, $sameRow, $links, $bottom]] = $browser->script(<<<'JS'
                const pages = document.querySelector('footer .footer-pages').getBoundingClientRect();
                const contacts = document.querySelector('footer .footer-contacts').getBoundingClientRect();
                return [Math.round(pages.left), Math.round(contacts.left), Math.round(pages.top) === Math.round(contacts.top),
                    [...document.querySelectorAll('footer .footer-pages a')].filter(a => a.getBoundingClientRect().height > 0).length,
                    document.querySelector('footer .footer-bottom').textContent.replace(/\s+/g, ' ').trim()];
            JS);

            $this->assertTrue($sameRow, 'the two columns stand side by side on a wide screen');
            $this->assertLessThan($contacts, $pages, 'pages on the left, contacts on the right, as on the live site');
            $this->assertSame(8, $links, 'the whole set of pages is in the footer too');
            $this->assertStringContainsString('Розробка Rudenko', $bottom);
            $browser->screenshot('p584-footer-1600');

            $this->viewport($browser, 375, 812);
            $browser->visit($this->origin().'/favourites/')->scrollIntoView('footer');
            [[$pagesTop, $contactsTop, $pageWidth, $viewport, $visible]] = $browser->script(<<<'JS'
                const pages = document.querySelector('footer .footer-pages').getBoundingClientRect();
                const contacts = document.querySelector('footer .footer-contacts').getBoundingClientRect();
                return [Math.round(pages.top), Math.round(contacts.top), document.documentElement.scrollWidth, window.innerWidth,
                    [...document.querySelectorAll('footer .footer-pages a')].filter(a => a.getBoundingClientRect().height > 0).length];
            JS);

            $this->assertLessThan($contactsTop, $pagesTop, 'on a phone one column stands under the other');
            $this->assertSame(8, $visible, 'and the information links are REACHABLE there, where the strip is hidden');
            $this->assertLessThanOrEqual($viewport, $pageWidth, "the footer pushed the page sideways: {$pageWidth} px in {$viewport}");
            $browser->screenshot('p584-footer-375');
        });
    }
}
