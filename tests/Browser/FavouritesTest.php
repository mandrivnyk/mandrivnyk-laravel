<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-591: «у вибране» is a switch, and only a browser can say that it switches.
 *
 * Three things are asked, and each is the sort a PHP test cannot reach: the button changes its state WITHOUT a
 * page change, the state survives the next page (because the server reads the same cookie the script wrote), and
 * the counter of the bottom bar moves with it.
 */
class FavouritesTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private function arrive(Browser $browser, string $path): void
    {
        $browser->visit($this->origin().$path);
        $browser->driver->manage()->deleteAllCookies();
        $browser->visit($this->origin().$path);
    }

    private function rentable(string $slug, string $uk): int
    {
        $product = $this->product($slug, uk: $uk);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        for ($day = 1; $day <= 3; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }

        return (int) $product->id;
    }

    private const READ = <<<'JS'
        const button = document.querySelector('[data-list-toggle="favourites"]');
        return [{
            pressed: button ? button.getAttribute('aria-pressed') : null,
            active: button ? button.classList.contains('is-active') : null,
            shown: button ? button.checkVisibility() : null,
            count: document.querySelector('[data-bar-node="favourites"] [data-bar-count]').textContent,
            cookie: (document.cookie.split('; ').find(p => p.indexOf('shop_favorites=') === 0) || '').slice('shop_favorites='.length),
        }];
    JS;

    public function test_the_button_switches_on_the_spot_and_the_state_survives_the_next_page(): void
    {
        $id = $this->rentable('p591b-tent', 'Намет P-591');

        $this->browse(function (Browser $browser) use ($id) {
            $this->viewport($browser, 1280, 900);
            $this->arrive($browser, '/product/p591b-tent/');
            $browser->pause(300);

            $before = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('false', $before['pressed']);
            $this->assertTrue($before['shown'], 'the script showed the button it was given hidden');
            $this->assertSame('0', $before['count']);

            $browser->script('document.querySelector(\'[data-list-toggle="favourites"]\').click();');
            $browser->pause(300);
            $on = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('true', $on['pressed'], 'a reader hears the state, not a colour');
            $this->assertTrue($on['active']);
            $this->assertSame('1', $on['count'], 'the bar counted it without a page change');
            $this->assertSame((string) $id, $on['cookie']);

            // The next page is drawn by the SERVER from that cookie: the button arrives pressed, it is not
            // corrected afterwards by a script.
            $browser->visit($this->origin().'/product/p591b-tent/')->pause(300);
            $kept = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('true', $kept['pressed']);
            $this->assertSame('1', $kept['count']);
            $browser->screenshot('p591-favourite-on');

            // And off again.
            $browser->script('document.querySelector(\'[data-list-toggle="favourites"]\').click();');
            $browser->pause(300);
            $off = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('false', $off['pressed']);
            $this->assertSame('0', $off['count']);
            $this->assertSame('', $off['cookie'], 'an empty list leaves no cookie behind');
        });
    }

    public function test_the_same_button_stands_in_the_category_list_and_the_page_shows_what_was_marked(): void
    {
        $id = $this->rentable('p591b-row', 'Намет у переліку');
        $category = $this->category('p591b-cat');
        $category->products()->attach($id, ['sort' => 0]);
        CatalogueProduct::whereKey($id)->update(['catalogue_category_id' => $category->id]);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $this->arrive($browser, '/category/p591b-cat/');
            $browser->pause(300);

            $browser->script('document.querySelector(\'[data-list-toggle="favourites"]\').click();');
            $browser->pause(300);
            $this->assertSame('1', $browser->driver->executeScript(self::READ)[0]['count']);
            $browser->screenshot('p591-favourite-row');

            $browser->visit($this->origin().'/favourites/')->pause(300);
            $browser->assertSee('Намет у переліку');
            $this->assertSame('1', $browser->driver->executeScript('return document.querySelector(\'[data-bar-node="favourites"] [data-bar-count]\').textContent;'));
        });
    }
}
