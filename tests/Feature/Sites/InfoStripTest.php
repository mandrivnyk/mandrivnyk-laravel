<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\StaticPage;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\ShopTime;
use App\Modules\Sites\Support\InfoPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-583: the strip of information pages above the header, which the storefront did not have at all - its header began
 * with the mark, while the live site opens with FAQ, rules, delivery, warranty, used gear, about, contacts and the
 * privacy policy (read off its `#topnav` on 2026-11-01).
 *
 * What is held here: the SET lives in one place and the strip prints it in that order; every link leads to a page that
 * really answers; a page the storefront cannot serve is absent instead of being a dead link; and the language is still
 * switched in one place, not two.
 * P-626: the cart wears the owner's SOLAR theme from this card on, as the home (P-619), the category
 * (P-620) and the product (P-623) already do. What is asked here is the STOREFRONT's frame, so the page
 * read is one that still wears it - `/favourites/`, which needs no fixture. NOT the sign-in page:
 * it is rate-limited (five a minute, P-? `customer-account`), and twenty guards knocking on it turned
 * the whole browser suite red with 429s. The frame is leaving the
 * site page by page; when the last one goes, these claims go with it rather than being pointed somewhere
 * else again.
 */
class InfoStripTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** The pages of the live strip, by the legacy ids the config names; `privacy-policy` has no Russian page. */
    private function infoPages(): void
    {
        $pages = [
            20 => ['uk' => ['faq/', 'Часті питання (FAQ)'], 'ru' => ['faq/', 'FAQ (частые вопросы)']],
            6 => ['uk' => ['pravila-prokatu-ta-kompensatsya/', 'Правила прокату та компенсація'], 'ru' => ['pravila-prokata-i-kompensatsiya/', 'Правила проката']],
            2 => ['uk' => ['dostavka-ta-oplata/', 'Доставка і оплата'], 'ru' => ['dostavka-i-oplata/', 'Доставка и оплата']],
            3 => ['uk' => ['garantya/', 'Гарантія'], 'ru' => ['garantiya/', 'Гарантия']],
            7 => ['uk' => ['sporyadzhennya-dlya-turizmu-bv/', 'Спорядження для туризму б/в'], 'ru' => ['snaryazhenie-dlya-turizma-bu/', 'Снаряжение б/у']],
            8 => ['uk' => ['pro-nas/', 'Про нас'], 'ru' => ['o-nas/', 'О нас']],
            1 => ['uk' => ['kontakti/', 'Контакти'], 'ru' => ['contact/', 'Контакты']],
            22 => ['uk' => ['privacy-policy/', 'Політика конфіденційності']],
        ];

        // P-597: the set is the owner's flag now, and the order is the order of the list of pages - so the fixture
        // switches the flag on and numbers `sort` by the place each page has in the live strip above.
        $place = 0;
        foreach ($pages as $legacyId => $byLocale) {
            $page = StaticPage::create(['legacy_id' => $legacyId, 'is_published' => true, 'in_info_strip' => true, 'sort' => ++$place]);
            foreach ($byLocale as $locale => [$slug, $name]) {
                $page->translations()->create(['locale' => $locale, 'slug' => $slug, 'name' => $name, 'title' => '', 'content' => '<p>text</p>']);
            }
        }
    }

    public function test_the_strip_prints_the_configured_set_in_the_live_sites_order_above_the_header(): void
    {
        $this->infoPages();

        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();

        $this->assertStringContainsString('class="info-strip"', $html);
        // Above the header, which is where the live site has it.
        $this->assertLessThan(strpos($html, '<header>'), strpos($html, 'class="info-strip"'), 'the strip stands above the header');

        preg_match('~<nav class="info-strip".*?</nav>~s', $html, $strip);
        preg_match_all('~<li><a href="([^"]+)"[^>]*>([^<]+)</a></li>~', $strip[0], $m, PREG_SET_ORDER);
        $this->assertSame([
            '/faq/',
            '/pravila-prokatu-ta-kompensatsya/',
            '/dostavka-ta-oplata/',
            '/garantya/',
            '/sporyadzhennya-dlya-turizmu-bv/',
            '/pro-nas/',
            '/kontakti/',
            '/privacy-policy/',
        ], array_column($m, 1), 'the order is the owner\'s own, which the migration seeded from the live site\'s');
        $this->assertSame('Часті питання (FAQ)', $m[0][2], 'the name is the page\'s own, not a word invented here');
    }

    public function test_every_link_of_the_strip_leads_to_a_page_that_answers(): void
    {
        $this->infoPages();

        foreach (['uk' => '/favourites/', 'ru' => '/ru/favourites/'] as $locale => $home) {
            $html = $this->get($this->at($home))->assertOk()->getContent();
            preg_match('~<nav class="info-strip".*?</nav>~s', $html, $strip);
            preg_match_all('~href="([^"]+)"~', $strip[0] ?? '', $m);

            $this->assertNotEmpty($m[1], $locale.': the strip has links');
            foreach ($m[1] as $href) {
                $answer = $this->get($this->at($href));
                $this->assertSame(200, $answer->getStatusCode(), $locale.': '.$href.' answers '.$answer->getStatusCode().' '.(string) $answer->headers->get('location'));
            }
        }
    }

    /**
     * The privacy policy has no Russian page - so it has no Russian address either (P-312), and a strip that printed
     * it in Russian would print a 404. It is absent instead, and that is the rule for every page that is hidden or
     * untranslated: the config says which pages belong to the set, the data says which of them can be shown.
     */
    public function test_a_page_the_storefront_cannot_serve_is_absent_not_a_dead_link(): void
    {
        $this->infoPages();

        $uk = InfoPages::links('uk');
        $ru = InfoPages::links('ru');

        $this->assertCount(8, $uk);
        $this->assertCount(7, $ru);
        $this->assertNotContains('privacy-policy/', array_column($ru, 'slug'), 'no Russian page, no Russian link');

        // And a page that is taken off the storefront drops out of the strip with it.
        StaticPage::query()->where('legacy_id', 3)->update(['is_published' => false]);
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        $this->assertStringNotContainsString('/garantya/', $html, 'a hidden page is a 404, so the strip does not point at it');
    }

    /**
     * P-584: the footer's column of pages is the SAME list as the strip - that is the whole point of InfoPages, and
     * it is what keeps the two from drifting. On a phone it is also the ONLY place those links are, because the strip
     * is hidden there.
     */
    public function test_the_footer_prints_the_same_set_the_strip_does_and_the_shops_own_contacts(): void
    {
        $this->infoPages();
        RentalShopSetting::fetch()->update(['phone' => '093 662 49 36', 'sender_email' => 'shop@example.test']);

        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        preg_match('~<footer>.*?</footer>~s', $html, $footer);
        preg_match('~<nav class="info-strip".*?</nav>~s', $html, $strip);

        preg_match_all('~<li><a href="([^"]+)"[^>]*>([^<]+)</a></li>~', $strip[0], $above, PREG_SET_ORDER);
        preg_match_all('~<li><a href="([^"]+)">([^<]+)</a></li>~', $footer[0], $below, PREG_SET_ORDER);
        $pagesBelow = array_values(array_filter(array_column($below, 1), fn (string $href): bool => ! str_starts_with($href, 'tel:') && ! str_starts_with($href, 'mailto:') && ! str_starts_with($href, 'http')));

        $this->assertSame(array_column($above, 1), $pagesBelow, 'the footer prints the same pages, in the same order');

        // The contacts are the shop's settings, not numbers typed into the view.
        $this->assertStringContainsString('<a href="tel:+380936624936">', $footer[0]);
        $this->assertStringContainsString('<a href="mailto:shop@example.test">shop@example.test</a>', $footer[0]);
        $this->assertStringContainsString(config('sites.prokat.google_reviews'), $footer[0], 'and the Google reviews go to the live site\'s own address');
    }

    public function test_the_bottom_line_of_the_footer_is_legacys_own_wording(): void
    {
        $this->infoPages();

        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        preg_match('~<p class="footer-bottom">.*?</p>~s', $html, $bottom);
        $text = preg_replace('/\s+/u', ' ', strip_tags($bottom[0]));

        $this->assertStringContainsString('© '.ShopTime::today()->year.' Mandrivnyk', $text, 'the year is the shop\'s own clock, not the server\'s');
        $this->assertStringContainsString('Оренда туристичного спорядження Київ, Львів, Україна', $text);
        $this->assertStringContainsString('Івано-Франківськ, Чернівці, Вінниця, Рівне, Одеса, Житомир. Доставка поштою.', $text, 'the line of cities, in legacy\'s own words');
        $this->assertStringContainsString('Розробка Rudenko', $text);

        // P-619: a page that still wears the storefront's own header; the home page is the SOLAR theme now.
        $ru = $this->get($this->at('/ru/favourites/'))->assertOk()->getContent();
        $this->assertStringContainsString('Разработка Rudenko', $ru);
        $this->assertStringContainsString('Аренда туристического снаряжения в Киеве', $ru);
    }

    public function test_the_set_is_named_in_one_place_and_the_views_do_not_list_it(): void
    {
        // P-597: that one place is the DATA - the flag on the page - and no longer a list in the config. A key of
        // that name coming back would be a second source of the set, and the two would part company in a week.
        $this->assertNull(config('sites.prokat.info_pages'));
        $this->assertStringNotContainsString(
            "'info_pages' =>",
            (string) file_get_contents(base_path('config/sites.php')),
            'the config names the set again',
        );

        foreach (['partials/info-strip', 'partials/footer', 'layouts/app'] as $view) {
            $source = (string) file_get_contents(resource_path('views/sites/prokat/'.$view.'.blade.php'));
            foreach (['faq', 'kontakti', 'pro-nas', 'privacy-policy'] as $slug) {
                $this->assertStringNotContainsString($slug, $source, $view.' spells out '.$slug.' instead of asking InfoPages');
            }
        }
    }

    /**
     * P-597: the switch in «Текстові сторінки» is the whole point - on the next page view the page is in both places
     * or in neither. Asked of the storefront after a change of the flag, because that is what the owner does.
     */
    public function test_the_owners_switch_adds_the_page_to_both_places_and_takes_it_out_of_both(): void
    {
        $this->infoPages();
        $strip = fn (string $html): array => preg_match('~<nav class="info-strip".*?</nav>~s', $html, $m) ? $m : [''];
        $footer = fn (string $html): array => preg_match('~<footer>.*?</footer>~s', $html, $m) ? $m : [''];

        // A page nobody put in the strip: it exists, it is published, and it is in neither place.
        $extra = StaticPage::create(['legacy_id' => 999, 'is_published' => true, 'in_info_strip' => false, 'sort' => 99]);
        $extra->translations()->create(['locale' => 'uk', 'slug' => 'orenda-velosipediv/', 'name' => 'Оренда велосипедів', 'title' => '', 'content' => '<p>text</p>']);

        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        $this->assertStringNotContainsString('/orenda-velosipediv/', $strip($html)[0]);
        $this->assertStringNotContainsString('/orenda-velosipediv/', $footer($html)[0]);

        // Switched on - and it is in BOTH, with no deploy and no cache to clear.
        $extra->update(['in_info_strip' => true]);
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        $this->assertStringContainsString('/orenda-velosipediv/', $strip($html)[0]);
        $this->assertStringContainsString('/orenda-velosipediv/', $footer($html)[0]);

        // Switched off on a page that WAS there - and it leaves both.
        StaticPage::query()->where('legacy_id', 1)->update(['in_info_strip' => false]);
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        $this->assertStringNotContainsString('/kontakti/', $strip($html)[0], 'taken out of the strip');
        $this->assertStringNotContainsString('/kontakti/', $footer($html)[0], 'and out of the footer with it');
        // ...and the page itself still answers: the strip is a set, not a publication state.
        $this->get($this->at('/kontakti/'))->assertOk();
    }

    /** The order is the order of the list of pages, and a change of it shows in both places at once. */
    public function test_the_order_follows_the_pages_own_order(): void
    {
        $this->infoPages();

        StaticPage::query()->where('legacy_id', 1)->update(['sort' => 0]);
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        preg_match('~<nav class="info-strip".*?</nav>~s', $html, $strip);
        preg_match_all('~<li><a href="([^"]+)"~', $strip[0], $m);

        $this->assertSame('/kontakti/', $m[1][0], 'the page the owner moved to the front stands first');
        $this->assertSame(InfoPages::links('uk')[0]['slug'], 'kontakti/');
    }

    public function test_the_language_is_still_switched_in_one_place(): void
    {
        $this->infoPages();

        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'aria-label="language"'), 'one switch on the page, not two different ones');
        preg_match('~<nav class="info-strip".*?</nav>~s', $html, $strip);
        $this->assertStringNotContainsString('hreflang', $strip[0], 'and it is not in the strip: the header already has it');
    }
}
