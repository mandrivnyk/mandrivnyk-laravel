<?php

namespace Tests\Feature\Sites;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-633, rounds four and five (the owner, 07.11): the header of the SOLAR storefront had THREE ways into the
 * catalogue - the coral «Каталог» button, the «Меню» button, and the row of top sections beside them. Two of
 * the three said what the third already said, so both are gone from the MARKUP at every width.
 *
 * Why this is read off the markup and not off a browser: a button taken away by a width comes back with the
 * next stylesheet, and no PHP test would see it go. `CatalogueNavTest` holds what only a browser can say -
 * that the row is not drawn on a phone and leaves no empty place. This holds the part that is structural.
 *
 * The one case that keeps the plain button is a shop with NO catalogue: there is no row to fall back on and
 * no page with the «▶ Каталог» accordion either, so the button it always had is the only entrance there is.
 */
class TheHeaderHasNoCatalogueButtonTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function header(string $path): string
    {
        $response = $this->get($this->at($path));
        $this->assertSame(200, $response->getStatusCode(), $path);
        $this->assertSame(1, preg_match('~<header.*?</header>~s', $response->getContent(), $m), $path);

        return $m[0];
    }

    public function test_neither_button_is_in_the_header_of_any_page_that_wears_the_theme(): void
    {
        $root = $this->category('p633r5-tourist', uk: 'Туристичне');
        $this->category('p633r5-tent', uk: 'Намети')->update(['parent_id' => $root->id]);
        $this->product('p633r5-prod');

        foreach (['/', '/category/p633r5-tourist/', '/product/p633r5-prod/'] as $path) {
            $header = $this->header($path);

            $this->assertStringNotContainsString('menu-toggle', $header, $path.': the «Меню» button only ever folded the row');
            $this->assertStringNotContainsString('catalog-button', $header, $path.': the coral «Каталог» button said what the row says');
            $this->assertStringNotContainsString('nav-drop--catalog', $header, $path);
            $this->assertStringNotContainsString('nav-panel--wide', $header, $path.': its wide panel went with it');

            // And what has to remain: the row itself, with the section that has sub-sections.
            $this->assertStringContainsString('id="v3-nav"', $header, $path);
            $this->assertStringContainsString('Туристичне', $header, $path);
        }
    }

    public function test_a_shop_with_no_catalogue_keeps_the_plain_button_because_it_is_the_only_entrance(): void
    {
        $header = $this->header('/');

        $this->assertStringContainsString('catalog-button', $header, 'with no catalogue there is no row to fall back on');
        $this->assertStringNotContainsString('menu-toggle', $header, 'the «Меню» button is gone even here - it folded a row that is empty');
        $this->assertStringNotContainsString('nav-drop--catalog', $header, 'and the plain link is a link, not the dropdown');
    }

    public function test_the_script_of_the_chrome_no_longer_carries_the_fold_or_its_marker(): void
    {
        $script = (string) file_get_contents(public_path('js/v3-nav.js'));

        $this->assertStringNotContainsString('data-menu-toggle', $script, 'the fold went with the button that opened it');
        $this->assertStringNotContainsString("classList.add('solar-js')", $script, 'and the class that dressed the fold went with the rule that used it');
    }
}
