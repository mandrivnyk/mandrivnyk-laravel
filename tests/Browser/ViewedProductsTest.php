<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-590: «Переглянуті» writes itself as the visitor walks the shop, and he can take a thing off the list.
 *
 * Only a browser can answer this one: the cookie is written by a script on a page that was served without it, the
 * counter has to move WITHOUT a reload, and «take it off» is a click that must change three things at once - the
 * cookie, the card and the number in the bar.
 */
class ViewedProductsTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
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

    private function arrive(Browser $browser, string $path): void
    {
        $browser->visit($this->origin().$path);
        $browser->driver->manage()->deleteAllCookies();
        $browser->visit($this->origin().$path);
    }

    private const COUNT = <<<'JS'
        return [{
            viewed: document.querySelector('[data-bar-node="viewed"] [data-bar-count]').textContent,
            cookie: (document.cookie.split('; ').find(p => p.indexOf('shop_viewed=') === 0) || '').slice('shop_viewed='.length),
            cards: [].map.call(document.querySelectorAll('[data-list-item] span'), s => s.textContent),
        }];
    JS;

    public function test_looking_at_things_fills_the_list_and_the_counter_moves_at_once(): void
    {
        $tent = $this->rentable('p590b-tent', 'Намет P-590');
        $bag = $this->rentable('p590b-bag', 'Рюкзак P-590');

        $this->browse(function (Browser $browser) use ($tent, $bag) {
            $this->viewport($browser, 1280, 900);
            $this->arrive($browser, '/product/p590b-tent/');
            $browser->pause(400);
            $first = $browser->driver->executeScript(self::COUNT)[0];

            // The page was served with a zero - the cookie did not exist when the server drew it - and the script
            // moved the number on the spot, without a reload. That is the half a PHP test cannot see.
            $this->assertSame('1', $first['viewed']);
            $this->assertSame((string) $tent, $first['cookie']);

            $browser->visit($this->origin().'/product/p590b-bag/')->pause(400);
            $second = $browser->driver->executeScript(self::COUNT)[0];
            $this->assertSame('2', $second['viewed']);
            $this->assertSame($bag.','.$tent, $second['cookie'], 'newest first, as legacy writes it');

            // The same thing twice is still one thing, and it goes to the front.
            $browser->visit($this->origin().'/product/p590b-tent/')->pause(400);
            $again = $browser->driver->executeScript(self::COUNT)[0];
            $this->assertSame('2', $again['viewed']);
            $this->assertSame($tent.','.$bag, $again['cookie']);

            $browser->screenshot('p590-viewed-counter');
        });
    }

    public function test_the_page_lists_them_and_the_button_takes_one_off(): void
    {
        $tent = $this->rentable('p590b-tent', 'Намет P-590');
        $bag = $this->rentable('p590b-bag', 'Рюкзак P-590');

        $this->browse(function (Browser $browser) use ($tent, $bag) {
            $this->viewport($browser, 1280, 900);
            $this->arrive($browser, '/product/p590b-tent/');
            $browser->visit($this->origin().'/product/p590b-bag/')->pause(400);
            $browser->visit($this->origin().'/viewed/')->pause(300);

            $seen = $browser->driver->executeScript(self::COUNT)[0];
            $this->assertSame(['Рюкзак P-590', 'Намет P-590'], $seen['cards'], 'newest first');
            $this->assertSame('2', $seen['viewed']);
            $browser->screenshot('p590-viewed-page');

            // Take the newest off: the card goes, the counter drops, and the cookie keeps the other one.
            $browser->script('document.querySelector(\'[data-list-remove][data-product="'.$bag.'"]\').click();');
            $browser->pause(500);
            $left = $browser->driver->executeScript(self::COUNT)[0];
            $this->assertSame(['Намет P-590'], $left['cards']);
            $this->assertSame('1', $left['viewed']);
            $this->assertSame((string) $tent, $left['cookie']);

            // And the last one leaves an empty list, which is a page of its own - the server's, so it is fetched.
            $browser->script('document.querySelector(\'[data-list-remove][data-product="'.$tent.'"]\').click();');
            $browser->pause(1200);
            $browser->assertSee('Ви ще нічого не дивилися.');
            $this->assertSame('0', $browser->driver->executeScript(self::COUNT)[0]['viewed']);
            $browser->screenshot('p590-viewed-empty');
        });
    }
}
