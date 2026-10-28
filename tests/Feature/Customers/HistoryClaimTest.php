<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\Claim\ClaimResult;
use App\Modules\Customers\Claim\HistoryClaim;
use App\Modules\Customers\Claim\PhoneGroupAnalyzer;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsPhoneGroups;
use Tests\TestCase;

/**
 * P-426: the claim of old history by a number, over the SEVEN classes of P-422 and the cases outside them. Every test
 * names what the account gets AND what it must not get, and checks the second against the cabinet (what the buyer would
 * see), not against the claim's own counters. All names and numbers are invented.
 */
class HistoryClaimTest extends TestCase
{
    use BuildsPhoneGroups;
    use RefreshDatabase;

    private function claim(string $phone, ?string $name = null, string $email = 'buyer@example.test'): array
    {
        $account = $this->accountFor($email);
        $result = (new HistoryClaim)->claim($account, $phone, $name);

        return [$account, $result];
    }

    public function test_class_one_holder_gives_the_one_row_that_has_orders_and_never_the_empty_rows(): void
    {
        $holder = $this->clientRow('Єдиний Власник', '501110001');
        $empty = $this->clientRow('Порожній Рядок', '501110001');
        $order = $this->orderOf($holder);

        [$account, $result] = $this->claim('+38 (050) 111-00-01');

        $this->assertSame(AccountClaim::GRANTED, $result->status);
        $this->assertSame('one_holder', $result->claim->class);
        $this->assertSame([$order->id], $this->cabinetOrderIds($account));
        $this->assertSame([$holder->id], $account->clients()->pluck('clients.id')->all(), 'the row without orders is not taken: it holds no history');
        $this->assertNotContains($empty->id, $account->clients()->pluck('clients.id')->all());
    }

    public function test_class_same_person_gives_everything_on_the_number(): void
    {
        $a = $this->orderOf($this->clientRow('Вигадана Особа', '501110002'));
        $b = $this->orderOf($this->clientRow('вигадана особа ', '501110002'), '2022-06-01 10:00:00');

        [$account, $result] = $this->claim('0501110002');

        $this->assertSame('same_person', $result->claim->class);
        $this->assertSame(AccountClaim::GRANTED, $result->status);
        $this->assertSame($this->idsOf([$a, $b]), $this->cabinetOrderIds($account));
    }

    public function test_class_same_person_variant_asks_for_the_name_and_gives_only_the_rows_that_answer_it(): void
    {
        $long = $this->orderOf($this->clientRow('Іван Вигаданий', '501110003'));
        $short = $this->orderOf($this->clientRow('Вигаданий', '501110003'), '2022-06-01 10:00:00');
        $longer = $this->orderOf($this->clientRow('Іван Вигаданий Другий', '501110003'), '2022-07-01 10:00:00');

        // every pair of the three is one name shortened or lengthened (so the class is the variant);
        // "Іван" is a part of the first and the third and of nothing in the second
        [$account, $result] = $this->claim('0501110003', 'Іван');

        $this->assertSame('same_person_variant', $result->claim->class);
        $this->assertSame(AccountClaim::PARTIAL, $result->status);
        $this->assertSame($this->idsOf([$long, $longer]), $this->cabinetOrderIds($account));
        $this->assertNotContains($short->id, $this->cabinetOrderIds($account), 'the row whose name does not answer is not given');
        $this->assertSame([2, 1, 2, 1], [$result->claim->rows_given, $result->claim->rows_withheld, $result->claim->orders_given, $result->claim->orders_withheld]);
    }

    public function test_class_same_person_variant_gives_nothing_to_a_claimant_who_names_no_one_or_the_wrong_one(): void
    {
        $this->orderOf($this->clientRow('Іван Вигаданий', '501110003'));
        $this->orderOf($this->clientRow('Вигаданий', '501110003'), '2022-06-01 10:00:00');

        foreach ([null, '', 'Зовсім Інший'] as $i => $name) {
            [$account, $result] = $this->claim('0501110003', $name, "who$i@example.test");
            $this->assertSame(AccountClaim::REFERRED, $result->status, var_export($name, true));
            $this->assertSame([], $this->cabinetOrderIds($account));
            $this->assertSame(0, $account->clients()->count());
        }
    }

    public function test_class_household_gives_the_rows_with_the_same_name_or_the_confirmed_email_and_not_the_other_person(): void
    {
        $mine = $this->orderOf($this->clientRow('Марія Спільна', '501110004'));
        $theirs = $this->orderOf($this->clientRow('Петро Спільна', '501110004'), '2022-08-01 10:00:00');

        [$account, $result] = $this->claim('0501110004', 'Марія Спільна');
        $this->assertSame('household', $result->claim->class);
        $this->assertSame([$mine->id], $this->cabinetOrderIds($account));
        $this->assertNotContains($theirs->id, $this->cabinetOrderIds($account));
    }

    public function test_class_household_does_not_accept_a_shortened_name_as_the_same_name(): void
    {
        $this->orderOf($this->clientRow('Марія Спільна', '501110004'));
        $this->orderOf($this->clientRow('Петро Спільна', '501110004'), '2022-08-01 10:00:00');

        // "Марія" is a part of "Марія Спільна": enough for the variant class, NOT for the household, which asks for the same name
        [$account, $result] = $this->claim('0501110004', 'Марія');

        $this->assertSame('household', $result->claim->class);
        $this->assertSame(AccountClaim::REFERRED, $result->status);
        $this->assertSame([], $this->cabinetOrderIds($account));
    }

    public function test_class_household_gives_the_row_whose_email_is_the_confirmed_email_of_the_account(): void
    {
        $this->orderOf($this->clientRow('Марія Спільна', '501110004'));
        $byMail = $this->orderOf($this->clientRow('Петро Спільна', '501110004', 'Petro@Example.test'), '2022-08-01 10:00:00');

        [$account] = $this->claim('0501110004', 'Хтось Інший', 'petro@example.test');

        $this->assertSame([$byMail->id], $this->cabinetOrderIds($account), 'the e-mail match is case-blind, and the name was not needed for this row');
    }

    public function test_an_email_that_is_not_confirmed_proves_nothing(): void
    {
        $this->orderOf($this->clientRow('Марія Спільна', '501110004'));
        $this->orderOf($this->clientRow('Петро Спільна', '501110004', 'petro@example.test'), '2022-08-01 10:00:00');
        $account = CustomerAccount::create(['name' => 'X', 'email' => 'petro@example.test', 'password' => 'correct-horse-9']);

        $result = (new HistoryClaim)->claim($account, '0501110004', 'Хтось Інший');

        $this->assertSame(AccountClaim::REFERRED, $result->status);
        $this->assertSame([], $this->cabinetOrderIds($account));
    }

    public function test_class_different_people_gives_nothing_and_goes_to_the_manager_whatever_name_is_given(): void
    {
        $this->orderOf($this->clientRow('Анна Перша', '501110005', 'anna@example.test'));
        $this->orderOf($this->clientRow('Богдан Другий', '501110005'), '2022-09-01 10:00:00');

        // the claimant names the exact name of one row AND signs in with that row's e-mail: still nothing (the rule says nothing by number)
        [$account, $result] = $this->claim('0501110005', 'Анна Перша', 'anna@example.test');

        $this->assertSame('different_people', $result->claim->class);
        $this->assertSame(AccountClaim::REFERRED, $result->status);
        $this->assertSame('manager', $result->claim->disposition);
        $this->assertSame([], $this->cabinetOrderIds($account));
        $this->assertSame([0, 2, 0, 2], [$result->claim->rows_given, $result->claim->rows_withheld, $result->claim->orders_given, $result->claim->orders_withheld]);
    }

    public function test_class_staff_number_gives_nothing_by_number_and_never_the_staff_row_even_by_its_email(): void
    {
        $admin = $this->staffRow('501110007', 'admin@example.test');
        $adminOrders = DB::table('orders')->where('customer_id', $admin->id)->pluck('id')->all();
        $real = $this->orderOf($this->clientRow('Справжній Орендар', '501110007'), '2023-01-01 10:00:00');

        [$account, $result] = $this->claim('0501110007', 'Справжній Орендар');
        $this->assertSame('staff_number', $result->claim->class);
        $this->assertSame([], $this->cabinetOrderIds($account), 'by the number alone the staff number gives nothing, not even to the exact name');

        // the permissive side: an account on the ADMIN's own e-mail still does not get the admin's orders
        [$adminAccount] = $this->claim('0501110007', 'Адмінський Рядок', 'admin@example.test');
        foreach ($adminOrders as $id) {
            $this->assertNotContains($id, $this->cabinetOrderIds($adminAccount));
        }
        $this->assertSame([], $this->cabinetOrderIds($adminAccount));

        // the one exception the rule writes: another row of the group whose e-mail is the account's
        $this->clientRow('Орендар З Поштою', '501110007', 'renter@example.test');
        $byMail = $this->orderOf(Client::where('email', 'renter@example.test')->first(), '2024-01-01 10:00:00');
        [$renter] = $this->claim('0501110007', null, 'renter@example.test');
        $this->assertSame([$byMail->id], $this->cabinetOrderIds($renter));
        $this->assertNotContains($real->id, $this->cabinetOrderIds($renter), 'the row without the e-mail stays with the manager');
    }

    public function test_class_no_history_has_nothing_to_give_and_records_nothing(): void
    {
        $this->clientRow('Магазинна Особа', '501110006', null, 'shop');
        $this->clientRow('Магазинна Особа', '501110006', null, 'shop');

        [$account, $result] = $this->claim('0501110006');

        $this->assertSame(ClaimResult::NOTHING, $result->status);
        $this->assertSame(0, AccountClaim::count());
        $this->assertSame(0, $account->clients()->count());
    }

    public function test_a_number_on_one_row_gives_all_that_rows_orders_and_an_unknown_number_gives_nothing(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $orders = [$this->orderOf($row), $this->orderOf($row, '2023-05-01 10:00:00'), $this->orderOf($row, '2024-05-01 10:00:00')];
        $this->orderOf($this->clientRow('Сторонній', '501119999'));

        [$account, $result] = $this->claim('+380501110008');

        $this->assertNull($result->claim->class, 'one row on the number: no group, so no class');
        $this->assertSame('all', $result->claim->disposition);
        $this->assertSame($this->idsOf($orders), $this->cabinetOrderIds($account), 'all of it, and only that number');

        $this->assertSame(ClaimResult::NOTHING, (new HistoryClaim)->claim($account, '0509999000')->status);
    }

    public function test_a_single_staff_row_on_a_number_nobody_shares_is_not_given_either(): void
    {
        $this->staffRow('501110009', 'lonely-admin@example.test');

        [$account, $result] = $this->claim('0501110009', null, 'lonely-admin@example.test');

        $this->assertSame(AccountClaim::REFERRED, $result->status);
        $this->assertSame([], $this->cabinetOrderIds($account));
        $this->assertSame(3, $result->claim->orders_withheld);
    }

    public function test_a_number_with_fewer_than_nine_digits_has_no_key_and_records_nothing(): void
    {
        $this->orderOf(Client::create(['name' => 'Без Ключа', 'phone' => '12345', 'phone_key' => null, 'source_site' => 'prokat']));

        [$account, $result] = $this->claim('12345');

        $this->assertSame(ClaimResult::SHORT, $result->status);
        $this->assertSame(0, AccountClaim::count());
        $this->assertSame([], $this->cabinetOrderIds($account));
    }

    public function test_a_row_another_account_owns_is_not_taken_from_it(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $order = $this->orderOf($row);
        $first = $this->accountFor('first@example.test');
        (new HistoryClaim)->claim($first, '0501110008');

        [$second, $result] = $this->claim('0501110008', null, 'second@example.test');

        $this->assertSame(AccountClaim::REFERRED, $result->status);
        $this->assertSame([], $this->cabinetOrderIds($second));
        $this->assertSame([$order->id], $this->cabinetOrderIds($first), 'the first owner keeps it');
        $this->assertSame(1, DB::table('customer_account_client')->where('client_id', $row->id)->count());
    }

    public function test_naming_the_same_number_twice_changes_nothing_and_a_second_guess_of_the_name_takes_nothing_more(): void
    {
        $this->orderOf($this->clientRow('Іван Вигаданий', '501110003'));
        $this->orderOf($this->clientRow('Іван Вигаданий Другий', '501110003'), '2022-06-01 10:00:00');
        $other = $this->orderOf($this->clientRow('Вигаданий', '501110003'), '2022-07-01 10:00:00');
        $account = $this->accountFor();
        $first = (new HistoryClaim)->claim($account, '0501110003', 'Іван');
        $links = DB::table('customer_account_client')->orderBy('id')->get()->all();
        $claims = DB::table('account_claims')->orderBy('id')->get()->all();

        $again = (new HistoryClaim)->claim($account, '+38 050 111 00 03', 'Вигаданий');

        $this->assertSame(ClaimResult::REPEAT, $again->status);
        $this->assertEquals($links, DB::table('customer_account_client')->orderBy('id')->get()->all(), 'not one link added or changed');
        $this->assertEquals($claims, DB::table('account_claims')->orderBy('id')->get()->all());
        $this->assertNotContains($other->id, $this->cabinetOrderIds($account), 'the other guess did not take what the first refused');
        $this->assertSame($first->claim->id, $again->claim->id);
    }

    public function test_the_claim_changes_no_client_and_moves_no_order(): void
    {
        $this->staffRow('501110007', 'admin@example.test');
        $this->orderOf($this->clientRow('Справжній Орендар', '501110007'));
        $this->orderOf($this->clientRow('Одинак', '501110008'));
        $this->orderOf($this->clientRow('Анна Перша', '501110005'));
        $this->orderOf($this->clientRow('Богдан Другий', '501110005'));
        $before = $this->untouchedNumbers();

        $account = $this->accountFor();
        foreach (['0501110007', '0501110008', '0501110005', '0501110008'] as $number) {
            (new HistoryClaim)->claim($account, $number, 'Одинак');
        }

        $this->assertSame($before, $this->untouchedNumbers(), 'clients and orders.customer_id as numbers, before and after');
    }

    public function test_the_analysis_of_one_number_is_the_analysis_of_that_number_inside_the_whole_database(): void
    {
        $this->orderOf($this->clientRow('Вигадана Особа', '501110002'));
        $this->orderOf($this->clientRow('вигадана особа', '501110002'));
        $this->orderOf($this->clientRow('Іван Вигаданий', '501110003'));
        $this->orderOf($this->clientRow('Вигаданий', '501110003'));
        $this->orderOf($this->clientRow('Марія Спільна', '501110004'));
        $this->orderOf($this->clientRow('Петро Спільна', '501110004'));
        $this->orderOf($this->clientRow('Анна Перша', '501110005'));
        $this->orderOf($this->clientRow('Богдан Другий', '501110005'));
        $this->clientRow('Магазинна Особа', '501110006', null, 'shop');
        $this->clientRow('Магазинна Особа', '501110006', null, 'shop');
        $this->staffRow('501110007');
        $this->orderOf($this->clientRow('Справжній Орендар', '501110007'));
        $this->orderOf($this->clientRow('Єдиний', '501110001'));
        $this->clientRow('Порожній', '501110001');

        $analyzer = new PhoneGroupAnalyzer;
        $whole = $analyzer->analyze(...$analyzer->load());
        $keys = DB::table('clients')->select('phone_key')->groupBy('phone_key')->havingRaw('count(*) > 1')->orderBy('phone_key')->pluck('phone_key')->all();
        $this->assertCount(count($whole['groups']), $keys);

        foreach ($keys as $i => $key) {
            $one = $analyzer->analyze(...$analyzer->load($key));
            $this->assertCount(1, $one['groups'], $key);
            $this->assertSame($whole['groups'][$i]['class'], $one['groups'][0]['class'], "number $key: the class alone equals the class in the whole database");
        }
    }
}
