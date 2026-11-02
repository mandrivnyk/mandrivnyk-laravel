<?php

namespace Tests\Browser;

use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-447: a used piece bought from its product page in a real Chrome, from the button to the "request sent" page,
 * with real clicks and real forms (the cart and the checkout live in a session, which `actingAs` and Livewire would
 * skip). Then the same piece asked for by a second visitor whose cart was filled before the first one sent his request.
 */
class BuyUsedTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    private function shop(): void
    {
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = $this->product('bu-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 9000, 'is_available' => true, 'sort' => 1]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3700, 'is_available' => true, 'sort' => 0]);
    }

    /** The product page to the confirmation step: the button, the cart, the contacts, the delivery. */
    private function toTheConfirmation(Browser $browser, string $name): void
    {
        $browser->visit(self::ORIGIN.'/product/bu-tent/')
            ->waitFor('.sale-offers button');
        $browser->addToTheCart('.sale-offers button')
            ->visit(self::ORIGIN.'/cart/')
            ->assertPresent('.cart__sale-line')
            ->assertSee('3 700');
        $browser->screenshot('buy-used-cart');
        // P-603: the way on is the submit of the ticks now, not a link.
        $browser->pressClearOfTheBar('.cart__checkout button')
            ->waitForLocation('/checkout/')
            ->type('name', $name)
            ->type('phone', '+38 (050) 123-45-67')
            ->pressClearOfTheBar('button[type=submit]')
            ->waitForLocation('/checkout/delivery/')
            ->radio('method', 'pickup')
            ->pressClearOfTheBar('button[type=submit]')
            ->waitForLocation('/checkout/confirm/')
            ->assertPresent('.checkout__sale-line')
            ->assertSee('3 700');
    }

    public function test_a_used_piece_is_bought_from_its_page_with_a_button_to_the_request_sent(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $this->shop();

            $browser->visit(self::ORIGIN.'/product/bu-tent/')->waitFor('.sale-offers button');
            $this->assertTrue($browser->element('.sale-offers button')->isDisplayed(), 'the button is on the screen');
            $this->assertSame('Купити', trim($browser->text('.sale-offers button')));
            $browser->screenshot('buy-used-product');

            $this->toTheConfirmation($browser, 'Браузерний Покупець');
            $browser->screenshot('buy-used-confirm');
            $browser->pressClearOfTheBar('.checkout__form button[type=submit]')
                ->waitForLocation('/checkout/success/');
            $browser->screenshot('buy-used-success');

            $order = Order::query()->latest('id')->firstOrFail();
            $item = OrderItem::query()->where('order_id', $order->id)->firstOrFail();
            $this->assertSame(OrderItemKind::Sale, $item->kind);
            $this->assertSame(3700.0, (float) $item->total_price);
            $this->assertNull($item->rental_booking_id);
            $this->assertSame(0, RentalBooking::query()->where('order_id', $order->id)->count());
            $this->assertSame(0, DB::table('deposits')->where('order_id', $order->id)->count());
            $this->assertSame('Браузерний Покупець', DB::table('clients')->where('id', $order->customer_id)->value('name'));
        });
    }

    /**
     * One Chrome, two visitors: the Selenium node of this stack serves one session at a time (a second one waits for
     * the first to time out, five minutes), so the second visitor is the same browser with another cookie jar. The
     * first stands on the confirmation step with the piece in his cart; the second goes the whole way; then the first's
     * cookies come back and he presses "send".
     */
    public function test_the_visitor_whose_piece_was_taken_meanwhile_is_told_so_and_no_second_order_is_made(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $this->shop();

            $this->toTheConfirmation($browser, 'Перший');
            $loser = $browser->driver->manage()->getCookies();
            $this->assertNotEmpty($loser, 'the first visitor has a session');

            $browser->driver->manage()->deleteAllCookies();
            $this->toTheConfirmation($browser, 'Другий');
            $browser->pressClearOfTheBar('.checkout__form button[type=submit]')->waitForLocation('/checkout/success/');
            $this->assertSame(1, OrderItem::query()->where('kind', 'sale')->count());

            $browser->driver->manage()->deleteAllCookies();
            foreach ($loser as $cookie) {
                $browser->driver->manage()->addCookie($cookie->toArray());
            }
            $browser->visit(self::ORIGIN.'/checkout/confirm/')
                ->assertPresent('.checkout__sale-line')
                ->pressClearOfTheBar('.checkout__form button[type=submit]')
                ->waitForLocation('/cart/')
                ->assertPresent('.cart__sale-taken')
                ->assertMissing('.cart__sale-line');
            $browser->screenshot('buy-used-first-visitor-told');

            $this->assertSame(1, OrderItem::query()->where('kind', 'sale')->count(), 'one piece, one sale line');
            $this->assertSame(1, Order::query()->count(), 'the first visitor made no order');
            $this->assertSame('Другий', DB::table('clients')->where('id', Order::query()->value('customer_id'))->value('name'));
        });
    }
}
