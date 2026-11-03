<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\RentalTariff;
use Facebook\WebDriver\WebDriverKeys;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-453: the field of the search stands in the header of the pages and a person can USE it - at 375 px as well as on a wide screen:
 * drawn, inside the window, on top (the element under its middle is the field itself), tall enough to put a finger on, with the
 * page not sliding sideways; on a phone it is folded into a square with the magnifier and unfolds under the finger; a word typed into it and the button pressed lead to the page of the results with the product on it.
 * The Feature test (SearchTest) holds the markup and the results; only a real Chrome can say the field is where a person can type.
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/favourites/` - one that still
 * wears it, needs no fixture and is not rate-limited (the sign-in page is, and twenty guards knocking
 * on it turned the browser suite red with 429s). The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
 */
class SearchInTheHeaderTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function tent(): void
    {
        $category = $this->category('search-cat');
        $product = $this->product('search-tent', uk: 'Прокат тримісного намету Alfa');
        $product->translations()->where('locale', 'uk')->update(['item_name' => 'Намет Alfa 3']);
        $category->products()->attach($product->id, ['sort' => 0]);
        $product->update(['catalogue_category_id' => $category->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => $day * 100]);
        }
    }

    /** @return array{field: array, button: array, page: array} the boxes of the field and the button, and the page's own width */
    private function measure(Browser $browser): array
    {
        return $browser->script(<<<'JS'
            const box = (el) => {
                const r = el.getBoundingClientRect();
                const top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                return {width: r.width, height: r.height, left: r.left, right: r.right, top: r.top, bottom: r.bottom, onTop: top === el, visibility: getComputedStyle(el).visibility, display: getComputedStyle(el).display};
            };
            return [{
                field: box(document.querySelector('.site-search__field')),
                button: box(document.querySelector('.site-search__button')),
                page: {scrollWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth, innerHeight: window.innerHeight},
            }];
        JS)[0][0];
    }

    /** One box must be drawn, inside the window, on top, and big enough to put a finger on. */
    private function assertUsable(array $b, string $what, int $width, int $height, int $minWidth, int $minHeight): void
    {
        $this->assertGreaterThanOrEqual($minWidth, $b['width'], "{$what}: too narrow to use");
        $this->assertGreaterThanOrEqual($minHeight, $b['height'], "{$what}: too low to put a finger on");
        $this->assertGreaterThanOrEqual(0, $b['left'], "{$what}: sticks out on the left");
        $this->assertLessThanOrEqual($width, $b['right'], "{$what}: sticks out on the right");
        $this->assertGreaterThanOrEqual(0, $b['top'], "{$what}: above the window");
        $this->assertLessThanOrEqual($height, $b['bottom'], "{$what}: below the first screen");
        $this->assertTrue($b['onTop'], "{$what}: covered by something else");
        $this->assertSame('visible', $b['visibility'], $what);
        $this->assertNotSame('none', $b['display'], $what);
    }

    public function test_at_375_px_and_at_1280_px_the_field_is_there_to_use_on_the_pages_of_the_shop(): void
    {
        $this->tent();
        $host = 'http://'.config('sites.prokat.host').':8000';

        $this->browse(function (Browser $browser) use ($host) {
            foreach ([375 => 812, 1280 => 800] as $width => $height) {
                $this->viewport($browser, $width, $height);
                foreach (['/favourites/', '/ru/favourites/', '/no-such-page-anywhere/'] as $path) {
                    $browser->visit($host.$path)->assertPresent('> header form.site-search input[name="query"]');
                    $m = $this->measure($browser);
                    $at = "{$path} at {$width}";

                    $this->assertSame($width, $m['page']['innerWidth'], 'the window really is that wide');
                    $this->assertLessThanOrEqual($width, $m['page']['scrollWidth'], "{$at}: the page slides sideways");
                    // On a phone the field is folded into a square with the magnifier (and the button is not there yet); wide, it is a field and a button.
                    $this->assertUsable($m['field'], "{$at}: the field", $width, $height, $width === 375 ? 36 : 180, 32);
                    if ($width === 1280) {
                        $this->assertUsable($m['button'], "{$at}: the button", $width, $height, 36, 32);
                    } else {
                        $this->assertSame('none', $m['button']['display'], "{$at}: a folded field has no button");
                    }
                }
                $browser->visit($host.'/favourites/')->screenshot("search-in-the-header-{$width}");
            }
        });
    }

    public function test_on_a_phone_the_folded_field_unfolds_to_a_row_a_person_can_type_in_and_folds_back(): void
    {
        $this->tent();
        $host = 'http://'.config('sites.prokat.host').':8000';

        $this->browse(function (Browser $browser) use ($host) {
            $this->viewport($browser, 375, 812);
            $browser->visit($host.'/favourites/');
            $folded = $this->measure($browser);

            $browser->click('.site-search__field');
            $open = $this->measure($browser);
            $browser->screenshot('search-unfolded-375');

            $this->assertGreaterThanOrEqual(250, $open['field']['width'], 'unfolded, the field is what a person can type a word of two or three syllables in');
            $this->assertGreaterThan($folded['field']['width'], $open['field']['width']);
            $this->assertUsable($open['button'], 'the button of the unfolded field', 375, 812, 36, 32);
            $this->assertLessThanOrEqual(375, $open['page']['scrollWidth'], 'the page slides sideways once the field is open');

            $browser->click('h1')->pause(200);
            $this->assertSame('none', $this->measure($browser)['button']['display'], 'it folds back when the focus leaves');
        });
    }

    public function test_a_word_typed_in_the_field_leads_to_the_product_and_the_word_stays_in_the_field(): void
    {
        $this->tent();
        $host = 'http://'.config('sites.prokat.host').':8000';

        $this->browse(function (Browser $browser) use ($host) {
            $this->viewport($browser, 375, 812);
            $browser->visit($host.'/favourites/')
                ->click('.site-search__field')
                ->type('.site-search__field', 'намет')
                ->click('.site-search__button')
                ->waitForText('Знайдено товарів: 1')
                ->assertPathIs('/search/')
                ->assertQueryStringHas('query', 'намет')
                ->assertSee('Прокат тримісного намету Alfa')
                ->assertInputValue('.site-search__field', 'намет');
            $browser->screenshot('search-results-375');

            // The Enter key, not the button: a person on a phone presses "go".
            $browser->click('.site-search__field')->type('.site-search__field', 'zzzqqq');
            $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::ENTER);
            $browser->waitForText('Не знайдено жодного товару.')
                ->assertQueryStringHas('query', 'zzzqqq');
            $browser->screenshot('search-nothing-375');
        });
    }
}
