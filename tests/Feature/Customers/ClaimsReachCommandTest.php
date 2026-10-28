<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\BuildsPhoneGroups;
use Tests\TestCase;

/**
 * P-426: `customers:claims:reach` counts the orders no claim can ever hand over. Over an invented set where the answer is
 * known by construction: the staff row (3 orders) is nobody's, the number without a key (1 order) is out of reach, the
 * number of different people (2) waits for a manager, the rest can be had. It reads only, prints no name, and two runs
 * print the same text.
 */
class ClaimsReachCommandTest extends TestCase
{
    use BuildsPhoneGroups;
    use RefreshDatabase;

    private function run_(): array
    {
        $code = Artisan::call('customers:claims:reach');

        return [$code, Artisan::output()];
    }

    public function test_the_orders_no_claim_can_give_are_counted_by_cause_and_nothing_is_written(): void
    {
        $this->staffRow('501110007', 'admin@example.test');                                           // 3 orders on the staff row, nobody's
        $this->orderOf($this->clientRow('Справжній Орендар', '501110007'));        // 1, a manager's (no e-mail to match)
        $this->orderOf($this->clientRow('Анна Перша', '501110005'));               // 2 of different people
        $this->orderOf($this->clientRow('Богдан Другий', '501110005'));
        $this->orderOf($this->clientRow('Одинак', '501110008'));                   // 1 on a number of one row, can be had
        $this->orderOf(Client::create(['name' => 'Без Ключа', 'phone' => '123', 'phone_key' => null, 'source_site' => 'prokat']));
        $before = $this->untouchedNumbers();

        [$code, $first] = $this->run_();
        [, $second] = $this->run_();

        $this->assertSame(0, $code, $first);
        $this->assertStringContainsString('orders: 8; на номері без придатного ключа (за номером недосяжні): 1', $first);
        $this->assertStringContainsString('single_row           замовлень    1  віддасть хоч якийсь вхід    1  не віддасть жоден    0', $first);
        $this->assertStringContainsString('different_people     замовлень    2  віддасть хоч якийсь вхід    0  не віддасть жоден    2', $first);
        $this->assertStringContainsString('staff_number         замовлень    4  віддасть хоч якийсь вхід    0  не віддасть жоден    4', $first);
        $this->assertStringContainsString('сума замовлень: 8 (зійшлося); не віддасть жоден вхід: 7', $first);
        $this->assertStringContainsString('нічиї: без ключа 1 + рядок адміна з легасі 3 = 4; лише менеджер (за фактом із замовлення): 3', $first);
        $this->assertStringContainsString('clients і orders до й після: не змінились', $first);
        $this->assertSame($first, $second, 'two runs print the same text');
        $this->assertSame($before, $this->untouchedNumbers());
        foreach (['Анна', 'Богдан', 'Одинак', 'Адмінський', '501110'] as $leak) {
            $this->assertStringNotContainsString($leak, $first, 'no name and no number in the output');
        }
    }
}
