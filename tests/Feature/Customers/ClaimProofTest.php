<?php

namespace Tests\Feature\Customers;

use App\Models\User;
use App\Modules\Customers\Claim\HistoryClaim;
use App\Modules\Customers\Claim\ProvenClaim;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsPhoneGroups;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-430: a number alone gives nothing; the claimant also names a fact from the history on it. Every test goes through the
 * real request (router, middleware, CSRF, throttle), and the question put to each is the cabinet: which orders the buyer
 * would see. The fact proves taking part in an order, not owning the number; the tests do not pretend otherwise. Invented data.
 */
class ClaimProofTest extends TestCase
{
    use BuildsPhoneGroups;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function numberOf(Order $order): string
    {
        return OrderNumber::format($order->number);
    }

    private function claimAs(CustomerAccount $account, array $fields): TestResponse
    {
        return $this->actingAs($account, 'customer')->post($this->at('/account/claim/'), $fields);
    }

    private function itemOn(Order $order, string $name, string $kind = 'rental'): void
    {
        DB::table('order_items')->insert([
            'order_id' => $order->id, 'kind' => $kind, 'name_snapshot' => $name, 'unit_price' => 100, 'quantity' => 1, 'total_price' => 100,
        ]);
    }

    /** A row belongs to one account at a time (P-426), so each variant of the fact starts from a number nobody holds. */
    private function releaseTheNumber(): void
    {
        DB::table('customer_account_client')->delete();
        DB::table('account_claims')->delete();
    }

    /** @return array{0: list<Order>, 1: Order} the three orders of a number with one client row, and an order of another number */
    private function oneHolderNumber(): array
    {
        $row = $this->clientRow('Одинак', '501110008');
        $orders = [$this->orderOf($row, '2022-05-01 10:00:00'), $this->orderOf($row, '2023-07-01 10:00:00'), $this->orderOf($row, '2024-09-01 10:00:00')];
        $this->itemOn($orders[0], 'Намет Вигаданий двомісний');
        $this->itemOn($orders[1], 'Рюкзак Вигаданий 60 л');
        $stranger = $this->orderOf($this->clientRow('Сторонній', '501119999'), '2022-05-01 10:00:00');
        $this->itemOn($stranger, 'Намет Вигаданий двомісний');

        return [$orders, $stranger];
    }

    public function test_the_number_alone_gives_nothing_for_every_kind_of_number(): void
    {
        [$orders] = $this->oneHolderNumber();
        $same = [$this->orderOf($this->clientRow('Вигадана Особа', '501110002')), $this->orderOf($this->clientRow('вигадана особа', '501110002'))];
        $account = $this->accountFor();

        foreach ([['0501110008', ''], ['0501110002', ''], ['0501110002', 'Вигадана Особа'], ['+38 (050) 111-00-08', 'Одинак']] as [$phone, $name]) {
            $response = $this->claimAs($account, ['phone' => $phone, 'name' => $name])->assertStatus(422);
            $this->assertStringContainsString('data-claim-fact-error="fact_required"', $response->getContent());
        }

        $this->assertSame([], $this->cabinetOrderIds($account));
        $this->assertSame(0, DB::table('customer_account_client')->count());
        $this->assertSame(0, AccountClaim::count());
        $this->assertSame(0, DB::table('account_claim_attempts')->count(), 'a bare number is not an attempt at a fact: nothing to count and nothing learned');
    }

    public function test_the_right_order_number_gives_what_the_claim_of_p426_gave(): void
    {
        [$orders] = $this->oneHolderNumber();
        $cases = [$this->numberOf($orders[2]), ltrim($this->numberOf($orders[2]), '#'), (string) $orders[2]->number];
        foreach ($cases as $i => $typed) {
            $account = $this->accountFor("order$i@example.test");
            $this->releaseTheNumber();
            $this->claimAs($account, ['phone' => '+38 (050) 111-00-08', 'order' => $typed])->assertStatus(303)->assertRedirect($this->at('/account/'));
            $this->assertSame($this->idsOf($orders), $this->cabinetOrderIds($account), "typed as $typed");
        }
        // the very same account without the door: the same orders (the claim itself is untouched)
        $direct = $this->accountFor('direct@example.test');
        (new HistoryClaim)->claim($direct, '0501110008');
        $this->assertSame($this->cabinetOrderIds($direct), $this->cabinetOrderIds(CustomerAccount::where('email', 'order0@example.test')->first()));
    }

    public function test_the_right_item_and_month_give_the_same_and_so_does_a_number_less_order(): void
    {
        [$orders] = $this->oneHolderNumber();
        DB::table('orders')->where('id', $orders[0]->id)->update(['number' => null]);
        $location = DB::table('locations')->insertGetId(['code' => 'proof', 'name' => 'Proof', 'role' => 'customer', 'address' => 'Proof', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('rental_bookings')->insert([
            'order_id' => $orders[1]->id, 'catalogue_product_id' => null, 'quantity' => 1, 'date_from' => '2023-08-30', 'date_to' => '2023-09-02',
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 100, 'total_price' => 300, 'deposit_amount' => null,
            'status' => 'returned', 'channel' => 'site', 'pickup_location_id' => $location, 'return_location_id' => $location,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // the order with no number is reached by what was taken and when (the placing month)
        foreach ([['намет  ВИГАДАНИЙ', '05.2022'], ['Намет', '2022-05'], ['двомісний', '5.2022']] as $i => [$item, $month]) {
            $account = $this->accountFor("item$i@example.test");
            $this->releaseTheNumber();
            $this->claimAs($account, ['phone' => '0501110008', 'item' => $item, 'month' => $month])->assertStatus(303);
            $this->assertSame($this->idsOf($orders), $this->cabinetOrderIds($account), "$item / $month");
        }
        // the month a booking ends in counts too
        $account = $this->accountFor('end@example.test');
        $this->releaseTheNumber();
        $this->claimAs($account, ['phone' => '0501110008', 'item' => 'Рюкзак вигаданий', 'month' => '09.2023'])->assertStatus(303);
        $this->assertSame($this->idsOf($orders), $this->cabinetOrderIds($account));
    }

    public function test_a_wrong_fact_gives_nothing_and_leaves_a_trace_of_who_and_which_number(): void
    {
        [$orders, $stranger] = $this->oneHolderNumber();
        $account = $this->accountFor('guesser@example.test', 'Підбирач');
        $wrong = [
            ['order' => '999999'],                                                       // no such order
            ['order' => $this->numberOf($stranger)],                                     // an order, but of ANOTHER number
            ['item' => 'Намет Вигаданий', 'month' => '01.2020'],                        // right item, wrong month
            ['item' => 'Каяк', 'month' => '05.2022'],                                    // wrong item, right month
            ['order' => $this->numberOf($orders[0]), 'item' => 'Каяк', 'month' => '05.2022'], // a right number does not excuse a wrong item
        ];
        foreach ($wrong as $i => $fact) {
            $acc = $this->accountFor("w$i@example.test");
            $response = $this->claimAs($acc, ['phone' => '0501110008'] + $fact)->assertStatus(422);
            $this->assertStringContainsString('data-claim-fact-error="unproven"', $response->getContent(), json_encode($fact));
            $this->assertSame([], $this->cabinetOrderIds($acc));
            $this->assertSame(0, DB::table('customer_account_client')->where('customer_account_id', $acc->id)->count());
            $this->assertSame(1, DB::table('account_claim_attempts')->where(['customer_account_id' => $acc->id, 'phone_key' => '501110008', 'outcome' => 'wrong_fact'])->count());
        }
        $this->assertSame(0, AccountClaim::count(), 'a refused attempt is not an act');

        // the manager sees it on the card of the number: who, how many
        $this->claimAs($account, ['phone' => '0501110008', 'order' => '111'])->assertStatus(422);
        $this->claimAs($account, ['phone' => '0501110008', 'order' => '222'])->assertStatus(422);
        Auth::shouldUse('web');
        $manager = User::factory()->fullAccess()->create();
        $html = $this->actingAs($manager)->get(ClientResource::getUrl('view', ['record' => Client::where('phone_key', '501110008')->first()]))->assertOk()->getContent();
        $this->assertStringContainsString('data-client-attempts', $html);
        $this->assertStringContainsString('guesser@example.test', $html);
        $this->assertMatchesRegularExpression('/data-attempt-account="'.$account->id.'">\s*<td>[^<]*guesser@example\.test<\/td>\s*<td>2<\/td>/', $html);
    }

    public function test_a_number_with_no_history_answers_like_a_wrong_fact(): void
    {
        $account = $this->accountFor();

        $response = $this->claimAs($account, ['phone' => '0509990000', 'order' => '1002050'])->assertStatus(422);

        $this->assertStringContainsString('data-claim-fact-error="unproven"', $response->getContent());
        $this->assertSame(1, DB::table('account_claim_attempts')->where('phone_key', '509990000')->count());
    }

    public function test_the_shape_of_the_fact_is_checked_before_anything_is_counted(): void
    {
        $this->oneHolderNumber();
        $account = $this->accountFor();
        $cases = [
            ['order' => 'abc', 'code' => 'order'], ['item' => 'Намет', 'code' => 'fact_pair'], ['month' => '05.2022', 'code' => 'fact_pair'],
            ['item' => 'Нам', 'month' => '05.2022', 'code' => 'item_short'], ['item' => 'Намет', 'month' => '13.2022', 'code' => 'month'],
            ['item' => 'Намет', 'month' => 'травень', 'code' => 'month'],
        ];
        foreach ($cases as $i => $fact) {
            $code = array_pop($fact);
            $response = $this->claimAs($this->accountFor("shape$i@example.test"), ['phone' => '0501110008'] + $fact)->assertStatus(422);
            $this->assertStringContainsString(e(trans('account.errors.'.$code, [], 'uk')), $response->getContent(), $code);
        }
        $this->assertSame(0, DB::table('account_claim_attempts')->count());
        $this->assertSame([], $this->cabinetOrderIds($account));
    }

    public function test_three_wrong_facts_on_one_number_shut_it_even_to_the_right_fact(): void
    {
        [$orders] = $this->oneHolderNumber();
        $account = $this->accountFor();

        for ($i = 0; $i < ProvenClaim::MAX_WRONG_PER_NUMBER; $i++) {
            $this->claimAs($account, ['phone' => '0501110008', 'order' => '90000'.$i])->assertStatus(422);
        }
        $this->claimAs($account, ['phone' => '0501110008', 'order' => $this->numberOf($orders[0])])->assertStatus(303);

        $this->assertSame([], $this->cabinetOrderIds($account));
        $this->assertSame(0, AccountClaim::count());
        $this->assertSame(['locked' => 1, 'wrong_fact' => 3], DB::table('account_claim_attempts')->selectRaw('outcome, count(*) c')->groupBy('outcome')->pluck('c', 'outcome')->all());
        $html = $this->actingAs($account, 'customer')->get($this->at('/account/'))->getContent();
        $this->assertStringContainsString('data-claim-status="locked"', $html);
        // another account is not shut out by it
        $other = $this->accountFor('other@example.test');
        $this->claimAs($other, ['phone' => '0501110008', 'order' => $this->numberOf($orders[0])])->assertStatus(303);
        $this->assertSame($this->idsOf($orders), $this->cabinetOrderIds($other));
    }

    public function test_an_account_cannot_name_more_than_three_different_numbers_and_the_fourth_goes_to_the_manager(): void
    {
        $numbers = [];
        foreach (['501110011', '501110012', '501110013', '501110014'] as $key) {
            $numbers[$key] = $this->orderOf($this->clientRow('Власник '.$key, $key));
        }
        $account = $this->accountFor();
        $keys = array_keys($numbers);

        // three numbers with the RIGHT fact each: all three are given
        foreach (array_slice($keys, 0, ProvenClaim::MAX_NUMBERS) as $key) {
            $this->claimAs($account, ['phone' => '0'.$key, 'order' => $this->numberOf($numbers[$key])])->assertStatus(303);
        }
        $this->assertSame($this->idsOf(array_slice($numbers, 0, 3)), $this->cabinetOrderIds($account));

        // the fourth, with the right fact too, is refused WITHOUT being evaluated
        $this->claimAs($account, ['phone' => '0'.$keys[3], 'order' => $this->numberOf($numbers[$keys[3]])])->assertStatus(303);
        $html = $this->actingAs($account, 'customer')->get($this->at('/account/'))->getContent();
        $this->assertStringContainsString('data-claim-status="over_limit"', $html);
        $this->assertSame($this->idsOf(array_slice($numbers, 0, 3)), $this->cabinetOrderIds($account));
        $this->assertSame(3, AccountClaim::count());
        $this->assertSame(1, DB::table('account_claim_attempts')->where(['phone_key' => $keys[3], 'outcome' => 'over_limit'])->count());

        // a number already claimed is still shown, not refused: it does not take a slot twice
        $this->claimAs($account, ['phone' => '0'.$keys[0], 'order' => $this->numberOf($numbers[$keys[0]])])->assertStatus(303);
        $this->assertStringContainsString('data-claim-status="repeat"', $this->actingAs($account, 'customer')->get($this->at('/account/'))->getContent());
    }

    public function test_numbers_tried_wrongly_take_a_slot_too_so_the_limit_cannot_be_walked_around(): void
    {
        $real = $this->orderOf($this->clientRow('Власник', '501110011'));
        $account = $this->accountFor();

        foreach (['509990001', '509990002', '509990003'] as $key) {
            $this->claimAs($account, ['phone' => '0'.$key, 'order' => '777'])->assertStatus(422);
        }
        $this->claimAs($account, ['phone' => '0501110011', 'order' => $this->numberOf($real)])->assertStatus(303);

        $this->assertSame([], $this->cabinetOrderIds($account));
        $this->assertSame(0, AccountClaim::count());
        $this->assertSame(1, DB::table('account_claim_attempts')->where('outcome', 'over_limit')->count());
    }

    public function test_the_door_does_not_decide_what_is_given_the_classes_of_p422_still_do(): void
    {
        $anna = $this->orderOf($this->clientRow('Анна Перша', '501110005'));
        $bohdan = $this->orderOf($this->clientRow('Богдан Другий', '501110005'), '2022-09-01 10:00:00');
        $account = $this->accountFor();

        // the fact is true (the claimant took part in an order here) and still nothing is given: two different people
        $this->claimAs($account, ['phone' => '0501110005', 'order' => $this->numberOf($anna), 'name' => 'Анна Перша'])->assertStatus(303);

        $this->assertSame([], $this->cabinetOrderIds($account));
        $this->assertSame('different_people', AccountClaim::first()->class);
        $this->assertNotContains($bohdan->id, $this->cabinetOrderIds($account));
    }
}
