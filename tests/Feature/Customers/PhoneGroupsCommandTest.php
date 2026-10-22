<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\Claim\PhoneGroupAnalyzer;
use App\Modules\Customers\Claim\PhoneGroupClass;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-422. The division of phone-key groups into claim classes. Names and numbers below are
 * invented; the point is that each class is reached by its own evidence, that the command
 * prints none of them, that it changes nothing and that a second run prints the same text.
 */
class PhoneGroupsCommandTest extends TestCase
{
    use RefreshDatabase;

    private int $legacy = 100;

    private function client(string $name, string $key, ?string $email = null, string $source = 'prokat'): Client
    {
        return Client::create([
            'name' => $name, 'phone' => '+38 (0'.substr($key, 0, 2).') '.substr($key, 2), 'phone_key' => $key,
            'email' => $email, 'source_site' => $source,
        ]);
    }

    private function order(Client $client, string $at = '2022-05-01 10:00:00', string $channel = 'site', bool $byStaff = false): Order
    {
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => 'returned', 'channel' => $channel,
            'currency' => 'UAH', 'total_amount' => 1000, 'discount_amount' => 0, 'shipping_amount' => 0,
            'legacy_id' => $this->legacy++,
        ]);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => $at]);
        DB::table('order_events')->insert([
            'order_id' => $order->id, 'type' => 'create', 'occurred_at' => $at, 'legacy_actor_id' => $byStaff ? 1 : null,
        ]);

        return $order;
    }

    private function link(Client $client, int $contact): void
    {
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => 'prokat', 'legacy_contact_id' => $contact]);
    }

    /** One group of every class, plus a solo number and a number with no usable key. */
    private function fixture(): void
    {
        // same person: the same name twice, minutes apart (a double submit)
        $a = $this->client('Вигадана Особа', '501110001', 'one@example.test');
        $b = $this->client('вигадана особа ', '501110001', 'one@example.test');
        $this->order($a, '2022-05-01 10:00:00');
        $this->order($b, '2022-05-01 10:04:00');

        // variant: the name shorter in one row
        $c = $this->client('Іван Вигаданий', '501110002');
        $d = $this->client('Вигаданий', '501110002');
        $this->order($c);
        $this->order($d, '2022-06-01 10:00:00');

        // variant by a typo
        $e = $this->client('Олексій Вигаданенко', '501110003');
        $f = $this->client('Олексій Вигаданенка', '501110003');
        $this->order($e);
        $this->order($f, '2022-07-01 10:00:00');

        // household: a common surname, a different given name
        $g = $this->client('Марія Спільна', '501110004');
        $h = $this->client('Петро Спільна', '501110004');
        $this->order($g);
        $this->order($h, '2022-08-01 10:00:00');

        // different people: nothing in common
        $i = $this->client('Анна Перша', '501110005');
        $j = $this->client('Богдан Другий', '501110005');
        $this->order($i);
        $this->order($j, '2022-09-01 10:00:00');

        // no history: two store contacts with no order
        $this->client('Магазинна Особа', '501110006', null, 'shop');
        $this->client('Магазинна Особа', '501110006', null, 'shop');

        // staff number: the admin row (three orders entered by staff) beside one ordinary row
        $admin = $this->client('Адмінський Рядок', '501110007', 'admin@example.test');
        $this->link($admin, 1);
        foreach (['2020-01-01', '2021-01-01', '2022-01-01'] as $day) {
            $this->order($admin, "$day 10:00:00", 'site', true);
        }
        $this->order($this->client('Справжній Орендар', '501110007'), '2023-01-01 10:00:00');

        // a solo number, and a row with no usable key
        $this->order($this->client('Одинак', '501110008'));
        $keyless = Client::create(['name' => 'Без Ключа', 'phone' => '123', 'phone_key' => null, 'source_site' => 'prokat']);
        $this->order($keyless);
    }

    private function analysis(): array
    {
        $analyzer = new PhoneGroupAnalyzer;

        return $analyzer->analyze(...$analyzer->load());
    }

    public function test_every_group_lands_in_the_class_its_own_evidence_names(): void
    {
        $this->fixture();
        $result = $this->analysis();

        $this->assertSame(7, $result['totals']['groups']);
        $classes = array_count_values(array_map(fn (array $g): string => $g['class']->value, $result['groups']));
        ksort($classes);
        $this->assertSame([
            'different_people' => 1, 'household' => 1, 'no_history' => 1, 'same_person' => 1,
            'same_person_variant' => 2, 'staff_number' => 1,
        ], $classes);
        $this->assertSame(7, array_sum($classes), 'the classes add up to the groups, none left over');
    }

    public function test_the_cause_comes_from_the_evidence_and_the_admin_trace_is_found_not_recalled(): void
    {
        $this->fixture();
        $result = $this->analysis();

        $causes = array_count_values(array_column($result['groups'], 'cause'));
        $this->assertSame(1, $causes['admin']);
        $this->assertSame(4, $causes['one_person']);
        $this->assertSame(2, $causes['different_people']);
        $this->assertCount(1, $result['staff_rows']);
        $row = array_values($result['staff_rows'])[0];
        $this->assertSame(3, $row['orders']);
        $this->assertSame(3, $row['entered_by_staff']);
        $this->assertTrue($row['legacy']);
        $this->assertSame(1, $result['tests']['staff_row_groups']);
    }

    public function test_orders_on_the_admin_row_return_to_nobody_and_the_rest_is_split_by_rule(): void
    {
        $this->fixture();
        $o = $this->analysis()['orders'];

        $this->assertSame(3, $o['on_legacy_staff_rows']);
        $this->assertSame(1, $o['solo_number']);
        $this->assertSame(1, $o['no_usable_number']);
        // all: the double submit (2). second: spelling (4) + household (2). manager: different (2) + staff group (4).
        $this->assertSame(['all' => 2, 'second' => 6, 'manager' => 6, 'nothing' => 0], $o['by_disposition']);
    }

    public function test_a_row_with_few_orders_or_few_staff_orders_is_not_taken_for_staff(): void
    {
        $ordinary = $this->client('Звичайний Покупець', '501110010');
        foreach (['2021-01-01', '2021-02-01', '2021-03-01'] as $day) {
            $this->order($ordinary, "$day 10:00:00");
        }
        $two = $this->client('Двічі Покупець', '501110011');
        $this->order($two, '2021-01-01 10:00:00', 'site', true);
        $this->order($two, '2021-02-01 10:00:00', 'site', true);

        $this->assertSame([], $this->analysis()['staff_rows']);
    }

    public function test_the_command_prints_the_classes_and_no_personal_value(): void
    {
        $this->fixture();

        $this->artisan('customers:clients:phone-groups', ['--groups' => true])
            ->expectsOutputToContain('сума по класах: 7, груп усього: 7 (зійшлося)')
            ->expectsOutputToContain('НЕ ПОВЕРТАЮТЬСЯ НІКОМУ (на рядку адміна з легасі, незалежного запису про орендаря немає): 3')
            ->doesntExpectOutputToContain('Вигадан')
            ->doesntExpectOutputToContain('Адмінський')
            ->doesntExpectOutputToContain('example.test')
            ->doesntExpectOutputToContain('50111000')
            ->doesntExpectOutputToContain('+38')
            ->assertSuccessful();
    }

    public function test_it_changes_nothing_and_a_second_run_prints_the_same(): void
    {
        $this->fixture();
        $before = DB::select('CHECKSUM TABLE clients')[0]->Checksum;
        $rows = Client::count();

        Artisan::call('customers:clients:phone-groups', ['--groups' => true]);
        $first = Artisan::output();
        Artisan::call('customers:clients:phone-groups', ['--groups' => true]);
        $second = Artisan::output();

        $this->assertSame($first, $second);
        $this->assertSame($before, DB::select('CHECKSUM TABLE clients')[0]->Checksum);
        $this->assertSame($rows, Client::count());
    }

    public function test_every_class_has_a_rule_in_words(): void
    {
        foreach (PhoneGroupClass::cases() as $class) {
            $this->assertGreaterThan(40, mb_strlen($class->rule()), $class->value);
            $this->assertContains($class->disposition(), ['all', 'second', 'manager', 'nothing']);
        }
    }
}
