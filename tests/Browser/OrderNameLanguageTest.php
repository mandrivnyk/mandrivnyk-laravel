<?php

namespace Tests\Browser;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-435 in a real Chrome: the order remembers the product's name in the language of the page it was placed from,
 * and the buyer's cabinet shows that name. Each walk is the visitor's own: sign in, product page, calculator dates,
 * cart, contacts, delivery, confirm, success, then the cabinet. The product has DIFFERENT names in the two languages,
 * so a cabinet in the wrong one cannot pass. In the uk walk the product is then deleted from under the order and the
 * cabinet is opened again: the snapshot still speaks, in the same language.
 */
class OrderNameLanguageTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    private function seedShop(string $slug, string $uk, string $ru): \App\Modules\Rental\Models\CatalogueProduct
    {
        Location::query()->exists() || Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = $this->product($slug, true, $uk, $ru);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);

        return $product;
    }

    private function buyer(string $email): CustomerAccount
    {
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => $email, 'password' => 'long-enough-1']);
        $account->markEmailAsVerified();

        return $account;
    }

    /** Signs in and places one order from the pages of `$prefix` ('' or '/ru'); returns the browser on the success page. */
    private function placeFrom(Browser $browser, string $prefix, string $slug, string $email, string $signIn, string $welcome): void
    {
        $browser->visit(self::ORIGIN.'/')->driver->manage()->deleteAllCookies();
        $browser->visit(self::ORIGIN.$prefix.'/account/login/')
            ->type('#account-email', $email)->type('#account-password', 'long-enough-1')
            ->press($signIn)->waitForText($welcome);

        $browser->visit(self::ORIGIN.$prefix.'/product/'.$slug.'/')->waitFor('[data-cart-add] button');
        $browser->script("document.querySelector('[data-calculator] [name=from]').value = '2031-07-12'; document.querySelector('[data-calculator] [name=to]').value = '2031-07-15';");
        $browser->click('[data-cart-add] button')->waitForLocation($prefix.'/cart/')->visit(self::ORIGIN.$prefix.'/checkout/')
            ->type('#checkout-name', 'Орест Покупець')->type('#checkout-phone', '+38 (050) 123-45-67')
            ->press('button[type=submit]')->waitForLocation($prefix.'/checkout/delivery/')
            ->radio('method', 'pickup')->press('button[type=submit]')->waitForLocation($prefix.'/checkout/confirm/')
            ->press('button[type=submit]')->waitForLocation($prefix.'/checkout/success/');
    }

    public function test_an_order_from_the_ukrainian_page_shows_the_ukrainian_name_even_after_the_product_is_gone(): void
    {
        $product = $this->seedShop('ln-tent', 'Тримісний намет Альфа', 'Трехместная палатка Альфа');
        $this->buyer('uk@example.com');

        $this->browse(function (Browser $browser) use ($product) {
            $this->viewport($browser, 1280, 900);
            $this->placeFrom($browser, '', 'ln-tent', 'uk@example.com', 'Увійти', 'Вітаємо, Орест!');

            $order = Order::query()->latest('id')->firstOrFail();
            $this->assertSame('uk', $order->locale);

            $browser->visit(self::ORIGIN.'/account/orders/'.$order->id.'/')
                ->assertSee('Тримісний намет Альфа')->assertDontSee('Трехместная палатка Альфа')
                ->screenshot('order-name-uk');

            // the product is taken away from under the order: the snapshot is all that is left, and it keeps the language.
            // The database refuses to delete a product an order stands on (a foreign key), so the keys are let go first -
            // the very state an imported line with no product in the catalogue is in (P-146).
            \Illuminate\Support\Facades\DB::table('order_items')->where('order_id', $order->id)->update(['catalogue_product_id' => null]);
            \Illuminate\Support\Facades\DB::table('rental_bookings')->where('order_id', $order->id)->update(['catalogue_product_id' => null]);
            $product->delete();
            $this->assertNull(\App\Modules\Rental\Models\CatalogueProduct::find($product->id));
            $browser->visit(self::ORIGIN.'/account/orders/'.$order->id.'/')
                ->assertSee('Тримісний намет Альфа')->assertDontSee('Трехместная палатка Альфа')
                ->screenshot('order-name-uk-product-gone');
        });
    }

    public function test_an_order_from_the_russian_page_shows_the_russian_name(): void
    {
        $this->seedShop('ln-tent-ru', 'Тримісний намет Бета', 'Трехместная палатка Бета');
        $this->buyer('ru@example.com');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $this->placeFrom($browser, '/ru', 'ln-tent-ru', 'ru@example.com', 'Войти', 'Орест');

            $order = Order::query()->latest('id')->firstOrFail();
            $this->assertSame('ru', $order->locale);

            $browser->visit(self::ORIGIN.'/ru/account/orders/'.$order->id.'/')
                ->assertSee('Трехместная палатка Бета')->assertDontSee('Тримісний намет Бета')
                ->screenshot('order-name-ru');
        });
    }
}
