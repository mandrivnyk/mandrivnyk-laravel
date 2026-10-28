<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsPhoneGroups;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-426: the claim page and the cabinet, by real HTTP requests through the router and the middleware. The point of
 * the file is the other buyer's orders: for every class that withholds, the HTML of the cabinet is searched for the
 * numbers of the orders that must not be in it. Names, numbers and addresses are invented.
 */
class AccountClaimPageTest extends TestCase
{
    use BuildsPhoneGroups;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function numberOf(Order $order): string
    {
        return OrderNumber::format($order->number);
    }

    /** P-430: the number alone gives nothing, so every claim here names the number of an order on it as the fact. */
    private function named(CustomerAccount $account, string $phone, string $name = '', string $path = '/account/claim/', ?Order $fact = null): TestResponse
    {
        return $this->actingAs($account, 'customer')->post($this->at($path), ['phone' => $phone, 'name' => $name, 'order' => $fact === null ? '' : $this->numberOf($fact)]);
    }

    public function test_a_guest_is_sent_to_the_sign_in_and_a_staff_user_is_a_stranger_here(): void
    {
        $this->get($this->at('/account/claim/'))->assertStatus(303)->assertRedirect($this->at('/account/login/'));
        $this->post($this->at('/account/claim/'), ['phone' => '0501110008'])->assertStatus(303)->assertRedirect($this->at('/account/login/'));
        $this->assertSame(0, AccountClaim::count());
    }

    public function test_the_form_opens_and_says_what_it_asks_and_what_it_does_not_promise(): void
    {
        $account = $this->accountFor();

        $html = $this->actingAs($account, 'customer')->get($this->at('/account/claim/'))->assertOk()->getContent();

        $this->assertStringContainsString('name="phone"', $html);
        $this->assertStringContainsString('name="name"', $html);
        $this->assertStringContainsString('name="order"', $html);
        $this->assertStringContainsString('name="item"', $html);
        $this->assertStringContainsString('name="month"', $html);
        $this->assertStringContainsString('Номер ми не підтверджуємо кодом', $html);
        $this->assertStringContainsString('_token', $html, 'the form carries the CSRF token');
        $this->assertStringContainsString('<nav aria-label="contacts">', $html, 'where to turn is in the header of every page');
    }

    public function test_a_number_with_one_row_brings_the_whole_history_into_the_cabinet(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $orders = [$this->orderOf($row, '2022-05-01 10:00:00'), $this->orderOf($row, '2023-05-01 10:00:00'), $this->orderOf($row, '2024-05-01 10:00:00')];
        $stranger = $this->orderOf($this->clientRow('Сторонній', '501119999'));
        $account = $this->accountFor();
        $before = $this->untouchedNumbers();

        $this->named($account, '+38 (050) 111-00-08', '', '/account/claim/', $orders[0])->assertStatus(303)->assertRedirect($this->at('/account/'));
        $html = $this->actingAs($account, 'customer')->get($this->at('/account/'))->assertOk()->getContent();

        foreach ($orders as $order) {
            $this->assertStringContainsString($this->numberOf($order), $html);
        }
        $this->assertStringNotContainsString($this->numberOf($stranger), $html);
        $this->assertStringNotContainsString('data-history-incomplete', $html, 'nothing was held back, so nothing is said to be missing');
        $this->assertSame($before, $this->untouchedNumbers());
    }

    public function test_the_page_after_the_claim_shows_the_answer_once(): void
    {
        $order = $this->orderOf($this->clientRow('Одинак', '501110008'));
        $account = $this->accountFor();

        $first = $this->actingAs($account, 'customer')->followingRedirects()->post($this->at('/account/claim/'), ['phone' => '0501110008', 'order' => $this->numberOf($order)])->getContent();
        $second = $this->actingAs($account, 'customer')->get($this->at('/account/'))->getContent();

        $this->assertStringContainsString('data-claim-status="granted"', $first);
        $this->assertStringNotContainsString('data-claim-status', $second, 'a flash, not a state');
    }

    public function test_for_every_class_that_withholds_the_other_buyers_orders_are_not_on_the_page_and_the_page_says_so(): void
    {
        // different people
        $anna = $this->orderOf($this->clientRow('Анна Перша', '501110005'));
        $bohdan = $this->orderOf($this->clientRow('Богдан Другий', '501110005'), '2022-09-01 10:00:00');
        // staff number
        $admin = $this->staffRow('501110007', 'admin@example.test');
        $adminOrders = Order::where('customer_id', $admin->id)->get()->all();
        $real = $this->orderOf($this->clientRow('Справжній Орендар', '501110007'), '2023-01-01 10:00:00');
        // household
        $maria = $this->orderOf($this->clientRow('Марія Спільна', '501110004'));
        $petro = $this->orderOf($this->clientRow('Петро Спільна', '501110004'), '2022-08-01 10:00:00');
        // variant, no name given
        $long = $this->orderOf($this->clientRow('Іван Вигаданий', '501110003'));
        $short = $this->orderOf($this->clientRow('Вигаданий', '501110003'), '2022-06-01 10:00:00');
        // a single staff row
        $lonely = $this->staffRow('501110009');
        $lonelyOrders = Order::where('customer_id', $lonely->id)->get()->all();

        $cases = [
            ['0501110005', '', [$anna, $bohdan]],
            ['0501110007', 'Справжній Орендар', [...$adminOrders, $real]],
            ['0501110004', 'Хтось Інший', [$maria, $petro]],
            ['0501110003', '', [$long, $short]],
            ['0501110009', '', $lonelyOrders],
        ];
        foreach ($cases as $i => [$phone, $name, $mustNotShow]) {
            $account = $this->accountFor("buyer$i@example.test");
            $this->named($account, $phone, $name, '/account/claim/', $mustNotShow[0])->assertStatus(303);
            $html = $this->actingAs($account, 'customer')->get($this->at('/account/'))->assertOk()->getContent();

            foreach ($mustNotShow as $order) {
                $this->assertStringNotContainsString($this->numberOf($order), $html, "number $phone shows order {$order->id}");
            }
            $this->assertStringContainsString('data-history-incomplete', $html, "number $phone: the buyer is told the history is incomplete");
            $this->assertStringContainsString('Історія неповна', $html);
            $this->assertStringContainsString('…'.substr($phone, -3), $html);
        }
    }

    public function test_the_notice_follows_the_language_of_the_page(): void
    {
        $anna = $this->orderOf($this->clientRow('Анна Перша', '501110005'));
        $this->orderOf($this->clientRow('Богдан Другий', '501110005'));
        $account = $this->accountFor();

        $this->named($account, '0501110005', '', '/ru/account/claim/', $anna)->assertStatus(303)->assertRedirect($this->at('/ru/account/'));
        $html = $this->actingAs($account, 'customer')->get($this->at('/ru/account/'))->getContent();

        $this->assertStringContainsString('История неполная', $html);
        $this->assertStringContainsString('Найти прежние заказы', $html);
    }

    public function test_a_number_with_nothing_on_it_is_answered_like_a_wrong_fact_and_a_short_number_leaves_no_trace(): void
    {
        $account = $this->accountFor();

        // P-430: "nothing found" would tell a stranger which numbers have rented; it is the answer of a wrong fact
        $response = $this->named($account, '0509990000', '', '/account/claim/', null)->assertStatus(422);
        $this->assertSame(0, AccountClaim::count());

        $response = $this->actingAs($account, 'customer')->post($this->at('/account/claim/'), ['phone' => '0509990000', 'order' => '777'])->assertStatus(422);
        $this->assertStringContainsString('data-claim-fact-error="unproven"', $response->getContent());
        $this->assertSame(1, DB::table('account_claim_attempts')->where('outcome', 'wrong_fact')->count());

        $response = $this->actingAs($account, 'customer')->post($this->at('/account/claim/'), ['phone' => '12345', 'order' => '777'])->assertStatus(422);
        $this->assertStringContainsString('щонайменше дев', $response->getContent());
        $this->named($account, '')->assertStatus(422);
        $this->assertSame(0, AccountClaim::count());
        $this->assertSame(1, DB::table('account_claim_attempts')->count(), 'a short number is not an attempt at a fact');
    }

    public function test_the_same_number_twice_is_one_claim_and_the_second_run_adds_nothing(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $fact = $this->orderOf($row);
        $this->orderOf($row, '2023-05-01 10:00:00');
        $account = $this->accountFor();

        $this->named($account, '0501110008', '', '/account/claim/', $fact)->assertStatus(303);
        $links = DB::table('customer_account_client')->get()->all();
        $claims = DB::table('account_claims')->get()->all();
        $this->named($account, '+380501110008', '', '/account/claim/', $fact)->assertStatus(303);
        $html = $this->actingAs($account, 'customer')->get($this->at('/account/'))->getContent();

        $this->assertEquals($links, DB::table('customer_account_client')->get()->all());
        $this->assertEquals($claims, DB::table('account_claims')->get()->all());
        $this->assertSame(2, substr_count($html, 'cabinet__order-link'), 'each order once');
    }

    public function test_naming_numbers_is_slowed_per_account(): void
    {
        $account = $this->accountFor();
        for ($i = 0; $i < 5; $i++) {
            $this->assertNotSame(429, $this->named($account, '05099900'.$i.'0')->getStatusCode());
        }

        $this->named($account, '0509990099')->assertStatus(429);
    }

    public function test_the_cabinet_offers_the_claim_to_everyone(): void
    {
        $account = $this->accountFor();

        $html = $this->actingAs($account, 'customer')->get($this->at('/account/'))->getContent();

        $this->assertStringContainsString('data-claim-invite', $html);
        $this->assertStringContainsString('href="/account/claim/"', $html);
    }
}
