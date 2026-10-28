<?php

namespace Tests\Feature\Customers;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Models\User;
use App\Modules\Customers\Claim\ClaimDecision;
use App\Modules\Customers\Claim\ClaimReopening;
use App\Modules\Customers\Claim\ClaimRevocation;
use App\Modules\Customers\Claim\HistoryClaim;
use App\Modules\Customers\Claim\ProvenClaim;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Filament\Resources\Clients\Pages\ClaimsAwaiting;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\AccountClaimReopening;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\BuildsPhoneGroups;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-432: the way back. A number shut for an account (P-430) is opened ONLY by a manager, and what the account then does is
 * a REAL attempt through the router, not a read of a flag; a claim taken back is put back by the manager, not named again by
 * the account. Every claim of the card is put to a request or an act: without the opening the account stays shut, with it
 * it can try, the limits of P-430 are the same afterwards, the trace is written, and the list shows the shut numbers and
 * the automatic hand-overs without a card of a client being opened. Invented data.
 */
class ClaimReopeningTest extends TestCase
{
    use BuildsPhoneGroups;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function manager(): User
    {
        return User::factory()->fullAccess()->create(['name' => 'Марія Менеджер']);
    }

    /** `actingAs($account, 'customer')` makes the customer guard the default for the rest of the test; staff must be put back on `web`. */
    private function staff(User $user): object
    {
        Auth::shouldUse('web');
        $this->actingAs($user, 'web');

        return new class
        {
            public function test(string $class): mixed
            {
                return Livewire::test($class);
            }
        };
    }

    private function staffGet(User $user): self
    {
        Auth::shouldUse('web');

        return $this->actingAs($user, 'web');
    }

    private function numberOf(Order $order): string
    {
        return OrderNumber::format($order->number);
    }

    private function claimAs(CustomerAccount $account, array $fields): TestResponse
    {
        // these tests make more claims in a minute than the throttle of the cabinet allows a person; the throttle is not what they test
        Cache::flush();

        return $this->actingAs($account, 'customer')->post($this->at('/account/claim/'), $fields);
    }

    private function wrong(CustomerAccount $account, string $phone, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->claimAs($account, ['phone' => $phone, 'order' => '90000'.$i])->assertStatus(422);
        }
    }

    private function open(CustomerAccount $account, string $key, ?User $by = null): void
    {
        $this->staff($by ?? $this->manager())->test(ClaimsAwaiting::class)
            ->mountAction('openNumber', ['account' => $account->id, 'key' => $key])->callMountedAction()->assertHasNoActionErrors();
    }

    /** @return array{0: list<Order>, 1: CustomerAccount} a number with one row and three orders, and an account that has missed three times */
    private function shutNumber(): array
    {
        $row = $this->clientRow('Одинак', '501110008');
        $orders = [$this->orderOf($row, '2022-05-01 10:00:00'), $this->orderOf($row, '2023-07-01 10:00:00'), $this->orderOf($row, '2024-09-01 10:00:00')];
        $account = $this->accountFor();
        $this->wrong($account, '0501110008', ProvenClaim::MAX_WRONG_PER_NUMBER);

        return [$orders, $account];
    }

    public function test_without_the_opening_the_account_stays_shut_even_to_the_right_fact(): void
    {
        [$orders, $account] = $this->shutNumber();

        $this->claimAs($account, ['phone' => '0501110008', 'order' => $this->numberOf($orders[0])])->assertStatus(303);
        $this->claimAs($account, ['phone' => '0501110008', 'order' => $this->numberOf($orders[0])])->assertStatus(303);

        $this->assertSame([], $this->cabinetOrderIds($account));
        $this->assertSame(0, AccountClaim::count());
    }

    public function test_after_the_opening_the_account_can_try_again_and_a_right_fact_gives_the_history(): void
    {
        [$orders, $account] = $this->shutNumber();
        $attempts = DB::table('account_claim_attempts')->pluck('id')->all();

        $this->open($account, '501110008');

        $this->claimAs($account, ['phone' => '0501110008', 'order' => $this->numberOf($orders[1])])->assertStatus(303);
        $this->assertSame($this->idsOf($orders), $this->cabinetOrderIds($account));
        $this->assertSame(1, AccountClaim::count());
        $this->assertSame($attempts, DB::table('account_claim_attempts')->orderBy('id')->pluck('id')->all(), 'the guesses already on record are neither changed nor deleted');
    }

    public function test_the_opening_gives_three_tries_by_the_one_rule_of_p430_and_then_the_number_is_shut_again(): void
    {
        [$orders, $account] = $this->shutNumber();
        $this->open($account, '501110008');

        $this->wrong($account, '0501110008', ProvenClaim::MAX_WRONG_PER_NUMBER);
        $this->claimAs($account, ['phone' => '0501110008', 'order' => $this->numberOf($orders[0])])->assertStatus(303);

        $this->assertSame([], $this->cabinetOrderIds($account), 'three new misses shut it again: opening is not a standing exemption');
        $this->assertSame(0, AccountClaim::count());
        // and two misses do not: the count is three, not one
        $this->open($account, '501110008');
        $this->wrong($account, '0501110008', 2);
        $this->claimAs($account, ['phone' => '0501110008', 'order' => $this->numberOf($orders[0])])->assertStatus(303);
        $this->assertSame($this->idsOf($orders), $this->cabinetOrderIds($account));
    }

    public function test_opening_a_number_beyond_the_limit_lets_that_number_in_and_does_not_move_the_limit(): void
    {
        $numbers = [];
        foreach (['501110011', '501110012', '501110013', '501110014', '501110015'] as $key) {
            $numbers[$key] = $this->orderOf($this->clientRow('Власник '.$key, $key));
        }
        $keys = array_keys($numbers);
        $account = $this->accountFor();
        foreach (array_slice($keys, 0, ProvenClaim::MAX_NUMBERS) as $key) {
            $this->claimAs($account, ['phone' => '0'.$key, 'order' => $this->numberOf($numbers[$key])])->assertStatus(303);
        }
        $this->claimAs($account, ['phone' => '0'.$keys[3], 'order' => $this->numberOf($numbers[$keys[3]])])->assertStatus(303);
        $this->assertSame(3, AccountClaim::count(), 'the fourth number is shut: over the limit');

        $this->open($account, $keys[3]);

        $this->claimAs($account, ['phone' => '0'.$keys[3], 'order' => $this->numberOf($numbers[$keys[3]])])->assertStatus(303);
        $this->assertSame(4, AccountClaim::count());
        $this->assertContains($numbers[$keys[3]]->id, $this->cabinetOrderIds($account));
        // a fifth number is still over the limit: the opening was for one number
        $this->claimAs($account, ['phone' => '0'.$keys[4], 'order' => $this->numberOf($numbers[$keys[4]])])->assertStatus(303);
        $this->assertSame(4, AccountClaim::count());
        $this->assertNotContains($numbers[$keys[4]]->id, $this->cabinetOrderIds($account));
    }

    public function test_every_opening_leaves_who_when_which_account_and_which_number(): void
    {
        [, $account] = $this->shutNumber();
        $other = $this->accountFor('other@example.test');
        $manager = $this->manager();

        $this->open($account, '501110008', $manager);

        $this->assertSame(1, AccountClaimReopening::count());
        $row = AccountClaimReopening::first();
        $this->assertSame([$account->id, '501110008', AccountClaimReopening::NUMBER, $manager->id], [$row->customer_account_id, $row->phone_key, $row->kind, $row->user_id]);
        $this->assertNotNull($row->created_at);
        $this->assertSame((int) DB::table('account_claim_attempts')->max('id'), (int) $row->after_attempt_id);
        $this->assertSame(0, AccountClaimReopening::where('customer_account_id', $other->id)->count());
        // a number that is not shut writes nothing, and a second press on a number already opened writes nothing
        $this->assertFalse(ClaimReopening::openNumber($account, '501110008', $manager));
        $this->assertFalse(ClaimReopening::openNumber($other, '501110008', $manager));
        $this->assertSame(1, AccountClaimReopening::count());
    }

    public function test_the_buyer_has_no_way_to_open_a_number_himself_not_by_asking_and_not_by_waiting(): void
    {
        [$orders, $account] = $this->shutNumber();

        $this->travel(30)->days();
        $this->claimAs($account, ['phone' => '0501110008', 'order' => $this->numberOf($orders[0])])->assertStatus(303);

        $this->assertSame([], $this->cabinetOrderIds($account));
        $this->assertSame(0, AccountClaimReopening::count());
    }

    public function test_the_press_is_asked_of_the_policy_both_ways(): void
    {
        [$orders, $account] = $this->shutNumber();
        $outsider = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Лише замовлення', [Power::Orders])->code]);
        $clients = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Лише клієнти', [Power::Clients])->code]);

        $this->staff($outsider)->test(ClaimsAwaiting::class)->assertForbidden();
        $this->assertSame(0, AccountClaimReopening::count());

        Gate::before(fn ($user, string $ability) => $ability === 'revokeClaim' ? false : null);
        try {
            $this->staff($this->manager())->test(ClaimsAwaiting::class)->mountAction('openNumber', ['account' => $account->id, 'key' => '501110008'])->callMountedAction();
        } catch (\Throwable) {
        }
        $this->assertSame(0, AccountClaimReopening::count(), 'a user who may open the page but not revoke cannot open a number');
    }

    public function test_the_press_opens_for_a_role_that_holds_the_clients_power(): void
    {
        [$orders, $account] = $this->shutNumber();
        $clients = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Лише клієнти', [Power::Clients])->code]);

        $this->open($account, '501110008', $clients);

        $this->assertSame(1, AccountClaimReopening::where('user_id', $clients->id)->count());
    }

    public function test_the_list_shows_the_shut_the_exhausted_and_the_automatic_without_opening_any_client_card(): void
    {
        [, $locked] = $this->shutNumber();
        // exhausted: an account that has named three numbers and was refused a fourth
        $numbers = [];
        foreach (['501110011', '501110012', '501110013', '501110014'] as $key) {
            $numbers[$key] = $this->orderOf($this->clientRow('Власник '.$key, $key));
        }
        $exhausted = $this->accountFor('exhausted@example.test', 'Вичерпала Межу');
        foreach ($numbers as $key => $order) {
            $this->claimAs($exhausted, ['phone' => '0'.$key, 'order' => $this->numberOf($order)])->assertStatus(303);
        }
        // handed automatically and then taken back: the case the owner measured on 22.10
        $solo = $this->clientRow('Одинак Другий', '501110020');
        $this->orderOf($solo);
        $gave = $this->accountFor('gave@example.test', 'Отримала Автоматично');
        $claim = (new HistoryClaim)->claim($gave, '0501110020')->claim;
        $manager = $this->manager();
        ClaimRevocation::revoke($claim, $manager);
        // a claim a manager had decided and then took back is not "given automatically", yet it too must be reachable for putting back
        $anna = $this->clientRow('Анна Перша', '501110005');
        $this->orderOf($anna);
        $this->orderOf($this->clientRow('Богдан Другий', '501110005'));
        $decided = (new HistoryClaim)->claim($this->accountFor('decided@example.test'), '0501110005')->claim;
        ClaimDecision::hand($decided, $manager, [$anna->id], 'назвала замовлення');
        ClaimRevocation::revoke($decided->fresh(), $manager);

        $html = $this->staffGet($manager)->get(ClientResource::getUrl('claims'))->assertOk()->getContent();

        $this->assertStringContainsString('data-closure-account="'.$locked->id.'" data-closure-state="locked"', $html);
        $this->assertStringContainsString('data-closure-account="'.$exhausted->id.'" data-closure-state="over_limit"', $html);
        $this->assertStringContainsString('data-automatic-claim="'.$claim->id.'" data-automatic-state="revoked"', $html);
        $this->assertStringContainsString('data-automatic-claim="'.$decided->id.'" data-automatic-state="revoked"', $html);
        $this->assertStringContainsString('data-reinstate', $html);
        $this->assertStringContainsString('data-open-number', $html);
        $this->assertStringContainsString('data-claims-awaiting-empty', $html, 'nothing waits: the page used to be empty here');
        // an account that merely missed twice is not shut
        $this->wrong($this->accountFor('twice@example.test'), '0501110008', 2);
        $this->assertStringNotContainsString('twice@example.test', $this->staffGet($manager)->get(ClientResource::getUrl('claims'))->getContent());
        // the way to the page says how many numbers are shut
        $this->assertStringContainsString('закритих номерів 2', $this->staffGet($manager)->get(ClientResource::getUrl('index'))->assertOk()->getContent());
    }

    public function test_a_number_leaves_the_list_once_opened(): void
    {
        [, $account] = $this->shutNumber();
        $manager = $this->manager();
        $this->assertStringContainsString('data-closure-account="'.$account->id.'"', $this->staffGet($manager)->get(ClientResource::getUrl('claims'))->getContent());

        $this->open($account, '501110008', $manager);

        $this->assertStringNotContainsString('data-closure-account="'.$account->id.'"', $this->staffGet($manager)->get(ClientResource::getUrl('claims'))->getContent());
    }

    public function test_the_buyer_is_told_what_to_do_every_time_not_once(): void
    {
        [, $account] = $this->shutNumber();

        $form = $this->actingAs($account, 'customer')->get($this->at('/account/claim/'))->assertOk()->getContent();
        $home = $this->actingAs($account, 'customer')->get($this->at('/account/'))->assertOk()->getContent();
        $home2 = $this->actingAs($account, 'customer')->get($this->at('/account/'))->assertOk()->getContent();

        foreach ([$form, $home, $home2] as $html) {
            $this->assertStringContainsString('data-claim-closed="locked"', $html);
            $this->assertStringContainsString('Це не означає, що історії немає', $html);
            $this->assertStringContainsString('контакти вгорі сторінки', $html);
        }
        // after the opening the notice is gone
        $this->open($account, '501110008');
        $this->assertStringNotContainsString('data-claim-closed', $this->actingAs($account, 'customer')->get($this->at('/account/'))->getContent());
    }

    public function test_a_claim_taken_back_is_put_back_by_the_manager_and_the_account_sees_the_orders_again(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $orders = [$this->orderOf($row), $this->orderOf($row, '2023-05-01 10:00:00')];
        $account = $this->accountFor();
        $claim = (new HistoryClaim)->claim($account, '0501110008')->claim;
        $taker = $this->manager();
        ClaimRevocation::revoke($claim, $taker);
        $this->assertSame([], $this->cabinetOrderIds($account));
        // the account cannot name the number again: that is what makes the undo a decision
        $this->assertSame('repeat', (new HistoryClaim)->claim($account, '0501110008')->status);
        $this->assertSame([], $this->cabinetOrderIds($account));

        $manager = $this->manager();
        $this->staff($manager)->test(ClaimsAwaiting::class)->mountAction('reinstate', ['claim' => $claim->id])->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame($this->idsOf($orders), $this->cabinetOrderIds($account));
        $claim->refresh();
        $this->assertFalse($claim->isRevoked());
        $this->assertSame($row->id, (int) DB::table('customer_account_client')->where('claim_id', $claim->id)->value('client_id'));
        $trace = AccountClaimReopening::where('kind', AccountClaimReopening::CLAIM)->firstOrFail();
        $this->assertSame([$claim->id, $manager->id, $taker->id], [$trace->account_claim_id, $trace->user_id, $trace->was_revoked_by_id]);
        $this->assertNotNull($trace->was_revoked_at);
        // and it can be taken back again, and the undo still removes exactly the links
        $this->assertTrue(ClaimRevocation::revoke($claim, $manager));
        $this->assertSame([], $this->cabinetOrderIds($account));
        $this->assertTrue(ClaimReopening::reinstate($claim->fresh(), $manager));
        $this->assertFalse(ClaimReopening::reinstate($claim->fresh(), $manager), 'a claim that is not taken back is not put back, and nothing is written twice');
        $this->assertSame(2, AccountClaimReopening::where('kind', AccountClaimReopening::CLAIM)->count());
    }

    public function test_a_row_that_became_another_accounts_is_not_put_back_and_nothing_is_written(): void
    {
        $first = $this->clientRow('Перший', '501110008');
        $second = $this->clientRow('Перший', '501110008');
        $this->orderOf($first);
        $this->orderOf($second);
        $account = $this->accountFor();
        $claim = (new HistoryClaim)->claim($account, '0501110008')->claim;
        $this->assertSame(2, $claim->rows_given);
        ClaimRevocation::revoke($claim, $this->manager());
        $stranger = $this->accountFor('stranger@example.test');
        DB::table('customer_account_client')->insert(['customer_account_id' => $stranger->id, 'client_id' => $second->id, 'claim_id' => null, 'created_at' => now(), 'updated_at' => now()]);

        try {
            ClaimReopening::reinstate($claim->fresh(), $this->manager());
            $this->fail('a row of another account was handed over');
        } catch (\DomainException) {
        }

        $this->assertSame(0, DB::table('customer_account_client')->where('customer_account_id', $account->id)->count(), 'the row that could go back did not either');
        $this->assertTrue($claim->fresh()->isRevoked());
        $this->assertSame(0, AccountClaimReopening::count());
    }

    public function test_a_claim_taken_back_before_the_record_existed_is_derived_and_checked_against_what_it_recorded(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $order = $this->orderOf($row);
        $other = $this->clientRow('Одинак', '501110008');
        $this->orderOf($other);
        $account = $this->accountFor();
        $claim = (new HistoryClaim)->claim($account, '0501110008')->claim;
        ClaimRevocation::revoke($claim, $this->manager());
        DB::table('account_claims')->where('id', $claim->id)->update(['revoked_clients' => null]); // as a claim taken back before P-432

        $this->assertTrue(ClaimReopening::reinstate($claim->fresh(), $this->manager()));
        $this->assertContains($order->id, $this->cabinetOrderIds($account));

        // the rule now gives something else than the claim recorded (a row has gone to another account): not guessed at
        ClaimRevocation::revoke($claim->fresh(), $this->manager());
        DB::table('account_claims')->where('id', $claim->id)->update(['revoked_clients' => null]);
        $stranger = $this->accountFor('stranger@example.test');
        DB::table('customer_account_client')->insert(['customer_account_id' => $stranger->id, 'client_id' => $other->id, 'claim_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        $this->expectException(\DomainException::class);
        ClaimReopening::reinstate($claim->fresh(), $this->manager());
    }

    public function test_a_claim_taken_back_now_is_put_back_with_exactly_the_rows_the_undo_removed_not_what_the_rule_says_today(): void
    {
        $mine = $this->orderOf($this->clientRow('Марія Спільна', '501110004'));
        $theirs = $this->orderOf($this->clientRow('Петро Спільна', '501110004'), '2022-08-01 10:00:00');
        $account = $this->accountFor();
        $claim = (new HistoryClaim)->claim($account, '0501110004', 'Марія Спільна')->claim;
        $this->assertSame([$mine->id], $this->cabinetOrderIds($account));
        ClaimRevocation::revoke($claim, $this->manager());
        // the rule would read another name now; the record of the undo does not
        DB::table('account_claims')->where('id', $claim->id)->update(['name_given' => 'Петро Спільна']);

        ClaimReopening::reinstate($claim->fresh(), $this->manager());

        $this->assertSame([$mine->id], $this->cabinetOrderIds($account));
        $this->assertNotContains($theirs->id, $this->cabinetOrderIds($account));
    }

    public function test_a_staff_row_is_not_handed_over_by_putting_a_claim_back(): void
    {
        $staff = $this->staffRow('501110006', 'boss@example.test');
        $rider = $this->clientRow('Райдер', '501110006');
        $this->orderOf($rider);
        $account = $this->accountFor();
        $claim = (new HistoryClaim)->claim($account, '0501110006')->claim;
        ClaimRevocation::revoke($claim, $this->manager());
        DB::table('account_claims')->where('id', $claim->id)->update(['revoked_clients' => null]);

        ClaimReopening::reinstate($claim->fresh(), $this->manager());

        $this->assertSame(0, DB::table('customer_account_client')->where('client_id', $staff->id)->count());
    }

    public function test_the_card_of_a_client_remembers_that_the_claim_was_put_back(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $this->orderOf($row);
        $claim = (new HistoryClaim)->claim($this->accountFor(), '0501110008')->claim;
        $manager = $this->manager();
        ClaimRevocation::revoke($claim, $manager);
        ClaimReopening::reinstate($claim->fresh(), $manager);

        $html = $this->staffGet($manager)->get(ClientResource::getUrl('view', ['record' => $row]))->assertOk()->getContent();

        $this->assertStringContainsString('раніше скасовано', $html);
        $this->assertStringContainsString('Марія Менеджер', $html);
    }
}
