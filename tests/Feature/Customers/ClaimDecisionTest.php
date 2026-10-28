<?php

namespace Tests\Feature\Customers;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Models\User;
use App\Modules\Customers\Claim\ClaimDecision;
use App\Modules\Customers\Claim\ClaimRevocation;
use App\Modules\Customers\Claim\HistoryClaim;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Filament\Resources\Clients\Pages\ClaimsAwaiting;
use App\Modules\Customers\Models\AccountClaim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Concerns\BuildsPhoneGroups;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-431: the manager's tool for the claims the classes of P-422 send to a person. The list is read by a real HTTP request;
 * handing over is compared with the automatic hand-over by the links it makes; the undo is run, not read; a staff row is
 * tried, not assumed. Invented data.
 */
class ClaimDecisionTest extends TestCase
{
    use BuildsPhoneGroups;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function manager(): User
    {
        return User::factory()->fullAccess()->create(['name' => 'Марія Менеджер']);
    }

    /** different_people on 501110005: two rows, one order each. @return array{0: \App\Modules\Customers\Models\Client, 1: \App\Modules\Customers\Models\Client} */
    private function differentPeople(string $key = '501110005'): array
    {
        $anna = $this->clientRow('Анна Перша', $key);
        $this->orderOf($anna);
        $bohdan = $this->clientRow('Богдан Другий', $key);
        $this->orderOf($bohdan);

        return [$anna, $bohdan];
    }

    public function test_one_list_shows_every_waiting_claim_with_what_the_manager_decides_on_and_nothing_else(): void
    {
        [$anna] = $this->differentPeople('501110005');
        $staff = $this->staffRow('501110006', 'boss@example.test');
        $rider = $this->clientRow('Райдер Вільний', '501110006');
        $this->orderOf($rider);
        $single = $this->clientRow('Одинак', '501110008');
        $this->orderOf($single);
        $waiting = $this->accountFor('waiting@example.test', 'Чекаюча Заявниця');
        $staffAsker = $this->accountFor('staff-asker@example.test', 'Друга Заявниця');
        $fine = $this->accountFor('fine@example.test', 'Вже Отримала');
        (new HistoryClaim)->claim($waiting, '0501110005', 'Анна Перша');
        (new HistoryClaim)->claim($staffAsker, '0501110006');
        (new HistoryClaim)->claim($fine, '0501110008'); // all, nothing kept back: not on the list

        $html = $this->actingAs($this->manager())->get(ClientResource::getUrl('claims'))->assertOk()->getContent();

        $this->assertStringContainsString('data-claims-awaiting-count="2"', $html);
        $this->assertStringContainsString('waiting@example.test', $html);
        $this->assertStringContainsString('staff-asker@example.test', $html);
        // P-432: the page now also lists what was handed over automatically, in its OWN section; it is still not a claim that waits
        $fine = AccountClaim::query()->where('customer_account_id', $fine->id)->firstOrFail();
        $this->assertStringNotContainsString('data-awaiting-claim="'.$fine->id.'"', $html);
        $this->assertStringContainsString('data-automatic-claim="'.$fine->id.'"', $html);
        $this->assertStringContainsString('Назване імʼя: Анна Перша', $html);
        $this->assertStringContainsString('На номері 2 рядків, з замовленнями 2, замовлень 2.', $html);
        $this->assertStringContainsString('імена без спільної частини', $html);
        $this->assertStringContainsString('номер персоналу', $html);
        $this->assertStringContainsString('data-row-state="staff"', $html);
        $this->assertStringContainsString('рядок персоналу, не віддається нікому', $html);
        $this->assertStringContainsString('data-row-state="free"', $html);
        $this->assertNotNull($anna);
        $this->assertNotNull($staff);
    }

    public function test_the_list_is_shut_to_a_user_without_the_clients_power(): void
    {
        $role = (new CreateRole)(null, 'Лише замовлення', [Power::Orders]);
        $orders = User::factory()->staff()->create(['role' => $role->code]);

        $this->actingAs($orders)->get(ClientResource::getUrl('claims'))->assertForbidden();
    }

    public function test_handing_over_makes_the_same_links_as_the_automatic_hand_over_and_the_undo_takes_both_away(): void
    {
        // staff number: the row whose e-mail is the account's goes automatically; the other rider is the manager's
        $this->staffRow('501110006', 'boss@example.test');
        $auto = $this->clientRow('Автоматичний', '501110006', 'buyer@example.test');
        $autoOrder = $this->orderOf($auto);
        $rider = $this->clientRow('Названий Заявницею', '501110006');
        $riderOrder = $this->orderOf($rider);
        $account = $this->accountFor('buyer@example.test');
        $own = $this->clientRow('Власний Рядок', '501110010');
        $ownOrder = $this->orderOf($own);
        DB::table('customer_account_client')->insert(['customer_account_id' => $account->id, 'client_id' => $own->id, 'claim_id' => null, 'created_at' => now(), 'updated_at' => now()]);

        $claim = (new HistoryClaim)->claim($account, '0501110006')->claim;
        $this->assertSame([$autoOrder->id, $ownOrder->id], $this->cabinetOrderIds($account));
        $autoLink = (array) DB::table('customer_account_client')->where('client_id', $auto->id)->first();
        $manager = $this->manager();

        $this->assertTrue(ClaimDecision::hand($claim, $manager, [$rider->id], 'Назвала замовлення на дзвінку'));

        $manualLink = (array) DB::table('customer_account_client')->where('client_id', $rider->id)->first();
        $shape = fn (array $link): array => array_diff_key($link, array_flip(['id', 'client_id', 'created_at', 'updated_at']));
        $this->assertSame($shape($autoLink), $shape($manualLink), 'same account, same claim_id: the manual link is the automatic one in everything but the row');
        $this->assertSame($claim->id, (int) $manualLink['claim_id']);
        $this->assertSame([$autoOrder->id, $riderOrder->id, $ownOrder->id], $this->cabinetOrderIds($account));

        $claim->refresh();
        $this->assertSame([2, 1, 2], [$claim->rows_given, $claim->rows_withheld, $claim->orders_given]);
        $this->assertSame(AccountClaim::HANDED, $claim->resolution);
        $this->assertSame($manager->id, $claim->resolved_by_id);
        $this->assertSame([$rider->id], $claim->resolved_clients);
        $this->assertSame('Назвала замовлення на дзвінку', $claim->resolution_reason);
        $this->assertNotNull($claim->resolved_at);

        // the undo, run: it takes both the automatic and the manual link, and not the checkout's
        $this->assertTrue(ClaimRevocation::revoke($claim, $manager));
        $this->assertSame([$ownOrder->id], $this->cabinetOrderIds($account));
        $this->assertSame(0, DB::table('customer_account_client')->where('claim_id', $claim->id)->count());
    }

    public function test_a_staff_row_is_not_handed_over_even_when_asked_for_by_hand(): void
    {
        $staff = $this->staffRow('501110006', 'boss@example.test');
        $rider = $this->clientRow('Райдер', '501110006');
        $this->orderOf($rider);
        $account = $this->accountFor('buyer@example.test');
        $claim = (new HistoryClaim)->claim($account, '0501110006')->claim;
        $manager = $this->manager();

        try {
            ClaimDecision::hand($claim, $manager, [$rider->id, $staff->id], 'усе одно');
            $this->fail('a staff row was handed over');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('персоналу', $e->getMessage());
        }
        $this->assertSame(0, DB::table('customer_account_client')->where('customer_account_id', $account->id)->count(), 'the whole decision stopped, the legitimate row too');
        $this->assertFalse($claim->fresh()->isResolved());

        // and the form does not offer it: a forged id is refused by the form itself
        Livewire::actingAs($manager)->test(ClaimsAwaiting::class)
            ->mountAction('hand', ['claim' => $claim->id])
            ->setActionData(['clients' => [$staff->id], 'reason' => 'підроблено'])
            ->callMountedAction()
            ->assertHasActionErrors();
        $this->assertSame(0, DB::table('customer_account_client')->where('client_id', $staff->id)->count());
    }

    public function test_the_page_hands_over_through_the_form_and_the_claim_leaves_the_list(): void
    {
        [$anna, $bohdan] = $this->differentPeople();
        $account = $this->accountFor();
        $claim = (new HistoryClaim)->claim($account, '0501110005')->claim;
        $manager = $this->manager();

        Livewire::actingAs($manager)->test(ClaimsAwaiting::class)
            ->mountAction('hand', ['claim' => $claim->id])
            ->setActionData(['clients' => [$anna->id], 'reason' => 'назвала замовлення'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame([$anna->id], DB::table('customer_account_client')->where('claim_id', $claim->id)->pluck('client_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(0, AccountClaim::query()->awaiting()->count());
        $this->assertStringContainsString('data-claims-awaiting-empty', $this->actingAs($manager)->get(ClientResource::getUrl('claims'))->getContent());
        $this->assertNotNull($bohdan);
    }

    public function test_the_two_answers_are_asked_of_the_policy_both_ways(): void
    {
        [$anna] = $this->differentPeople();
        $claim = (new HistoryClaim)->claim($this->accountFor(), '0501110005')->claim;
        $role = (new CreateRole)(null, 'Лише замовлення', [Power::Orders]);
        $outsider = User::factory()->staff()->create(['role' => $role->code]);
        $clients = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Лише клієнти', [Power::Clients])->code]);

        // forbidden: the outsider reaches neither answer (mounting the action asks first)
        Livewire::actingAs($outsider)->test(ClaimsAwaiting::class)->assertForbidden();
        $this->assertFalse($claim->fresh()->isResolved());

        // allowed: a role with only the Clients power refuses and the answer is written
        Livewire::actingAs($clients)->test(ClaimsAwaiting::class)
            ->mountAction('refuse', ['claim' => $claim->id])
            ->setActionData(['reason' => 'не схоже на правду'])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertSame(AccountClaim::REFUSED, $claim->fresh()->resolution);
        $this->assertNotNull($anna);
    }

    public function test_the_press_asks_revoke_claim_even_for_someone_who_can_open_the_page(): void
    {
        [$anna] = $this->differentPeople();
        $claim = (new HistoryClaim)->claim($this->accountFor(), '0501110005')->claim;
        // today the same power opens the page and holds the ability; a deny on the ability alone shows the press asks it
        Gate::before(fn ($user, string $ability) => $ability === 'revokeClaim' ? false : null);

        foreach ([['refuse', ['reason' => 'причина']], ['hand', ['clients' => [$anna->id], 'reason' => 'причина']]] as [$name, $data]) {
            try {
                Livewire::actingAs($this->manager())->test(ClaimsAwaiting::class)->mountAction($name, ['claim' => $claim->id])->setActionData($data)->callMountedAction();
            } catch (\Throwable) {
            }
        }
        $this->assertFalse($claim->fresh()->isResolved());
        $this->assertSame(0, DB::table('customer_account_client')->where('claim_id', $claim->id)->count());
    }

    public function test_a_refusal_leaves_a_trace_and_the_buyer_is_told_each_state(): void
    {
        [$anna] = $this->differentPeople();
        $account = $this->accountFor();
        $claim = (new HistoryClaim)->claim($account, '0501110005')->claim;
        $manager = $this->manager();

        $asBuyer = fn (): string => $this->actingAs($account, 'customer')->get($this->at('/account/'))->assertOk()->getContent();
        $this->assertStringContainsString('data-claim-manager-state="awaiting"', $asBuyer());

        $this->assertTrue(ClaimDecision::refuse($claim, $manager, 'Заявник не назвав товару'));

        $claim->refresh();
        $this->assertSame([AccountClaim::REFUSED, $manager->id, 'Заявник не назвав товару'], [$claim->resolution, $claim->resolved_by_id, $claim->resolution_reason]);
        $this->assertNotNull($claim->resolved_at);
        $html = $asBuyer();
        $this->assertStringContainsString('data-claim-manager-state="refused"', $html);
        $this->assertStringNotContainsString('data-claim-manager-state="awaiting"', $html);
        $this->assertStringNotContainsString('Заявник не назвав товару', $html, 'the reason is for the staff');
        $this->assertStringContainsString('отказал', $this->actingAs($account, 'customer')->get($this->at('/ru/account/'))->getContent());
        Auth::shouldUse('web');
        $this->assertStringContainsString('менеджер відмовив', $this->actingAs($manager)->get(ClientResource::getUrl('view', ['record' => $anna]))->getContent());

        // one decision per claim; a handed claim says handed
        $this->assertFalse(ClaimDecision::refuse($claim, $manager, 'ще раз'));
        $this->assertFalse(ClaimDecision::hand($claim, $manager, [$anna->id], 'передумав'));
        $this->assertSame('Заявник не назвав товару', $claim->fresh()->resolution_reason);
    }

    public function test_a_handed_claim_tells_the_buyer_it_was_handed_and_both_answers_need_a_reason(): void
    {
        [$anna] = $this->differentPeople();
        $account = $this->accountFor();
        $claim = (new HistoryClaim)->claim($account, '0501110005')->claim;
        $manager = $this->manager();

        foreach ([fn () => ClaimDecision::refuse($claim, $manager, '  '), fn () => ClaimDecision::hand($claim, $manager, [$anna->id], '')] as $attempt) {
            try {
                $attempt();
                $this->fail('a decision without a reason was written');
            } catch (\DomainException) {
            }
        }
        $this->assertFalse($claim->fresh()->isResolved());

        ClaimDecision::hand($claim, $manager, [$anna->id], 'дзвінок');

        $this->assertStringContainsString('data-claim-manager-state="handed"', $this->actingAs($account, 'customer')->get($this->at('/account/'))->getContent());
    }

    public function test_the_automatic_classes_do_not_go_to_the_list(): void
    {
        $a = $this->clientRow('Анна Перша', '501110005');
        $this->orderOf($a);
        $b = $this->clientRow('Анна Перша', '501110005');
        $this->orderOf($b); // same_person: all
        $c = $this->clientRow('Іван Петренко', '501110007');
        $this->orderOf($c);
        $d = $this->clientRow('Іван Петренко-Коваль', '501110007');
        $this->orderOf($d); // household or variant: second
        (new HistoryClaim)->claim($this->accountFor(), '0501110005');
        (new HistoryClaim)->claim($this->accountFor('other@example.test'), '0501110007', '');

        $this->assertSame(0, AccountClaim::query()->awaiting()->count());
    }
}
