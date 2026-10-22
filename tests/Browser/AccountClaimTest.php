<?php

namespace Tests\Browser;

use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Orders\Numbering\OrderNumber;
use Laravel\Dusk\Browser;
use Tests\Concerns\BuildsPhoneGroups;
use Tests\DuskTestCase;

/**
 * P-426 in a real Chrome: a buyer signs in, follows the link from the cabinet, types the number and READS the answer.
 * A number with one client row brings the whole history; a number shared by different people brings none of it and
 * the page says the history is incomplete; naming the number again changes nothing. The text is asked of the browser
 * (`assertSee`), not read from the markup. The screenshots are the proof of "the buyer sees that it is incomplete".
 */
class AccountClaimTest extends DuskTestCase
{
    use BuildsPhoneGroups;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    private function signIn(Browser $browser, string $email): void
    {
        $browser->visit(self::ORIGIN.'/')->driver->manage()->deleteAllCookies();
        $browser->visit(self::ORIGIN.'/account/login/')
            ->type('#account-email', $email)->type('#account-password', 'correct-horse-9')
            ->press('Увійти')->waitForText('Вітаємо');
    }

    /** P-430: the number alone gives nothing, so the number of an order on it goes with it. */
    private function claimFromTheCabinet(Browser $browser, string $phone, string $order, string $name = ''): void
    {
        $browser->clickLink('Знайти давні замовлення')->waitForText('Знайти давні замовлення', 5)
            ->type('#account-phone', $phone)->type('#account-claim-order', $order);
        if ($name !== '') {
            $browser->type('#account-claim-name', $name);
        }
        $browser->press('Знайти')->waitFor('[data-claim-status]');
    }

    public function test_a_number_with_one_row_brings_the_whole_history_and_the_page_does_not_call_it_incomplete(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $orders = [$this->orderOf($row, '2022-05-01 10:00:00'), $this->orderOf($row, '2023-05-01 10:00:00'), $this->orderOf($row, '2024-05-01 10:00:00')];
        $stranger = $this->orderOf($this->clientRow('Сторонній', '501119999'));
        $this->accountFor('orest@example.com');
        $before = $this->untouchedNumbers();

        $this->browse(function (Browser $browser) use ($orders, $stranger) {
            $browser->resize(1280, 900);
            $this->signIn($browser, 'orest@example.com');
            $browser->assertSee('Замовлень поки немає');
            $this->claimFromTheCabinet($browser, '+38 (050) 111-00-08', OrderNumber::format($orders[0]->number));

            $browser->assertPathIs('/account/')->assertSee('Знайшли ваші замовлення за цим номером');
            foreach ($orders as $order) {
                $browser->assertSee(OrderNumber::format($order->number));
            }
            $browser->assertDontSee(OrderNumber::format($stranger->number))->assertDontSee('Історія неповна')
                ->assertMissing('[data-history-incomplete]')->screenshot('claim-complete-1280');
        });

        $this->assertSame($before, $this->untouchedNumbers(), 'clients and orders.customer_id as numbers, before and after');
    }

    public function test_a_number_shared_by_different_people_brings_nothing_and_the_buyer_sees_the_history_is_incomplete(): void
    {
        $first = $this->orderOf($this->clientRow('Анна Перша', '501110005'));
        $second = $this->orderOf($this->clientRow('Богдан Другий', '501110005'), '2022-09-01 10:00:00');
        $this->accountFor('anna@example.com');

        $this->browse(function (Browser $browser) use ($first, $second) {
            $browser->resize(1280, 900);
            $this->signIn($browser, 'anna@example.com');
            $this->claimFromTheCabinet($browser, '0501110005', OrderNumber::format($first->number), 'Анна Перша');

            $browser->assertSee('Історія неповна')->assertSee('…005')->assertSee('Замовлень поки немає')
                ->assertDontSee(OrderNumber::format($first->number))->assertDontSee(OrderNumber::format($second->number))
                ->assertVisible('[data-history-incomplete]')->screenshot('claim-incomplete-1280');
        });

        $this->assertSame(1, AccountClaim::count());
    }

    public function test_naming_the_same_number_again_changes_nothing(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $fact = OrderNumber::format($this->orderOf($row)->number);
        $this->orderOf($row, '2023-05-01 10:00:00');
        $this->accountFor('twice@example.com');

        $this->browse(function (Browser $browser) use ($fact) {
            $browser->resize(1280, 900);
            $this->signIn($browser, 'twice@example.com');
            $this->claimFromTheCabinet($browser, '0501110008', $fact);
            $this->assertSame(2, count($browser->elements('.cabinet__order-link')));
            $links = \Illuminate\Support\Facades\DB::table('customer_account_client')->get()->all();

            $this->claimFromTheCabinet($browser, '+380501110008', $fact);
            $browser->assertSee('вже вказували')->screenshot('claim-again-1280');
            $this->assertSame(2, count($browser->elements('.cabinet__order-link')), 'each order once');
            $this->assertEquals($links, \Illuminate\Support\Facades\DB::table('customer_account_client')->get()->all());
        });

        $this->assertSame(1, AccountClaim::count());
    }
}
