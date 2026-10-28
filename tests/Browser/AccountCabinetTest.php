<?php

namespace Tests\Browser;

use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Facebook\WebDriver\WebDriverBy;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-424 in a real Chrome: a buyer signs in through the form and SEES their orders, the dates, the day to return and the
 * deposit terms; an empty cabinet says something; another client's order does not open by its address; and at 375 px
 * the pages do not slide sideways. The text on the page is asked of the browser (`assertSee`), not read from the markup.
 */
class AccountCabinetTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    private function buyer(string $email): CustomerAccount
    {
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => $email, 'password' => 'long-enough-1']);
        $account->markEmailAsVerified();

        return $account;
    }

    private function orderOf(?CustomerAccount $owner, int $number, string $phone, string $name, string $slug): Order
    {
        $client = Client::create(['name' => 'Клієнт', 'phone' => $phone, 'phone_key' => substr($phone, -9), 'source_site' => 'prokat']);
        $owner?->clients()->attach($client->id);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => 'paid', 'channel' => 'site', 'currency' => 'UAH',
            'total_amount' => '1234.0000', 'discount_amount' => 0, 'shipping_amount' => 0, 'number' => $number,
            'deposit_document_percent' => 50, 'deposit_documents' => ['Водійські права'], 'deposit_forms' => ['Готівка'],
        ]);
        $product = $this->product($slug);
        $place = Location::query()->first() ?? Location::create(['code' => 'cab', 'name' => 'Cab', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $booking = RentalBooking::create([
            'order_id' => $order->id, 'catalogue_product_id' => $product->id, 'quantity' => 1, 'date_from' => '2031-08-12', 'date_to' => '2031-08-16',
            'billed_days' => 4, 'is_weekend' => false, 'unit_price' => 300, 'total_price' => '1234.0000', 'deposit_amount' => '3000.00',
            'status' => 'paid', 'channel' => 'site', 'pickup_location_id' => $place->id, 'return_location_id' => $place->id,
        ]);
        $order->items()->create([
            'catalogue_product_id' => $product->id, 'rental_booking_id' => $booking->id, 'kind' => OrderItemKind::Rental,
            'name_snapshot' => $name, 'unit_price' => 300, 'quantity' => 1, 'total_price' => '1234.0000',
        ]);

        return $order;
    }

    private function signIn(Browser $browser, string $email): void
    {
        // The browser outlives a test: whoever was signed in by the one before is still in, and the form would not open.
        $browser->visit(self::ORIGIN.'/')->driver->manage()->deleteAllCookies();
        $browser->visit(self::ORIGIN.'/account/login/')
            ->type('#account-email', $email)->type('#account-password', 'long-enough-1')
            ->press('Увійти')->waitForText('Вітаємо, Орест!');
    }

    public function test_a_signed_in_buyer_sees_the_orders_the_return_date_and_the_deposit_and_not_anothers(): void
    {
        $mine = $this->buyer('orest@example.com');
        $order = $this->orderOf($mine, 1, '0501234567', 'Мій намет', 'my-tent');
        $foreign = $this->orderOf($this->buyer('other@example.com'), 2, '0679876543', 'Чужий намет', 'other-tent');

        $this->browse(function (Browser $browser) use ($foreign) {
            $this->viewport($browser, 1280, 900);
            $this->signIn($browser, 'orest@example.com');
            $browser->assertSee('Ваші замовлення')->assertSee('#1001')->assertSee('Оплачена бронь')->assertSee('з 12.08.2031 до 16.08.2031')->assertSee('1 234 грн')
                ->assertDontSee('Чужий намет')->assertDontSee('#1002')
                ->screenshot('cabinet-list-1280')
                ->clickLink('#1001')->waitForText('Повернути до')
                ->assertSee('16.08.2031')->assertSee('Мій намет')->assertSee('3 000 грн')->assertSee('вносите 50% суми застави')
                ->assertSee('Водійські права')->assertSee('Готівка')
                ->screenshot('cabinet-order-1280');

            $browser->visit(self::ORIGIN.'/account/orders/'.$foreign->id.'/')->assertDontSee('Чужий намет')->assertDontSee('#1002')->assertDontSee('Водійські права');
            $this->assertSame(404, $this->statusOf($browser), 'the foreign order is not found');
        });
    }

    /**
     * P-471: the cabinet reads the order's SAVED lines. A Russian page names the documents and the forms in Russian, a text
     * the dictionary does not know (a third document added later) stays as saved, and the saved values are not touched.
     */
    public function test_the_russian_cabinet_names_the_saved_documents_and_forms_in_russian(): void
    {
        $mine = $this->buyer('ru-orest@example.com');
        $order = $this->orderOf($mine, 7, '0502223344', 'Мій намет', 'ru-tent');
        $saved = ['Водійські права', 'Закордонний паспорт (біометричний)', 'Посвідка на проживання'];
        $order->update(['deposit_documents' => $saved, 'deposit_forms' => ['Готівка', 'Переказ на рахунок']]);

        $this->browse(function (Browser $browser) use ($order) {
            $this->viewport($browser, 1280, 900);
            $browser->visit(self::ORIGIN.'/')->driver->manage()->deleteAllCookies();
            $browser->visit(self::ORIGIN.'/ru/account/login/')
                ->type('#account-email', 'ru-orest@example.com')->type('#account-password', 'long-enough-1')
                ->press('Войти')->waitForText('Здравствуйте, Орест!');
            $browser->visit(self::ORIGIN.'/ru/account/orders/'.$order->id.'/')->waitForText('Документы, которые принимаем');
            $text = $browser->text('main') ?: $browser->driver->findElement(WebDriverBy::tagName('body'))->getText();
            fwrite(STDERR, "\nP471-RU-CABINET: ".preg_replace('/\s+/u', ' ', $text)."\n");
            $browser->assertSee('Документы, которые принимаем: Водительские права, Загранпаспорт (биометрический), Посвідка на проживання')
                ->assertSee('Вносите: Наличные, Перевод на счёт')
                ->assertDontSee('Водійські права')->assertDontSee('Готівка');
        });

        $this->assertSame(['Водійські права', 'Закордонний паспорт (біометричний)', 'Посвідка на проживання'], $order->fresh()->deposit_documents, 'the snapshot is not rewritten');
        $this->assertSame(['Готівка', 'Переказ на рахунок'], $order->fresh()->deposit_forms);
    }

    public function test_an_empty_cabinet_says_why_and_what_to_do(): void
    {
        $this->buyer('empty@example.com');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $this->signIn($browser, 'empty@example.com');
            $browser->assertSee('Замовлень поки немає')->assertSee('До каталогу')->screenshot('cabinet-empty-1280');
        });
    }

    public function test_at_375_px_the_list_and_the_order_do_not_slide_sideways(): void
    {
        $mine = $this->buyer('narrow@example.com');
        $order = $this->orderOf($mine, 3, '0501112233', str_repeat('Дуже довга назва наметуповітряної моделі ', 3), 'narrow-tent');

        $this->browse(function (Browser $browser) use ($order) {
            $this->viewport($browser, 375, 812);
            $this->signIn($browser, 'narrow@example.com');

            foreach (['/account/' => 'cabinet-list-375', '/account/orders/'.$order->id.'/' => 'cabinet-order-375'] as $path => $shot) {
                $browser->visit(self::ORIGIN.$path)->assertSee('#1003');
                [[$pageWidth, $viewport]] = $browser->script('return [document.documentElement.scrollWidth, window.innerWidth];');
                $browser->screenshot($shot);
                $this->assertSame(375, $viewport);
                $this->assertLessThanOrEqual($viewport, $pageWidth, "{$path} slides sideways: {$pageWidth} px in a {$viewport} px window");
            }
            $browser->assertSee('Повернути до')->assertSee('16.08.2031')->assertSee('3 000 грн');
        });
    }

    /** The status code of the page the browser is on, asked of the browser itself. */
    private function statusOf(Browser $browser): int
    {
        [[$status]] = $browser->script("return [performance.getEntriesByType('navigation')[0].responseStatus];");

        return (int) $status;
    }
}
