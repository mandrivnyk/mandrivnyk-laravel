<?php

namespace Tests\Feature\Customers;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Models\User;
use App\Modules\Customers\Claim\ClaimRevocation;
use App\Modules\Customers\Claim\HistoryClaim;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Filament\Resources\Clients\Pages\ViewClient;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BuildsPhoneGroups;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-426: the claim is visible to the manager on the card of the client and the manager can take it back. Proved by
 * the undo itself: the account loses exactly the orders the claim gave, the undo is recorded with who and when, the
 * same account cannot take the number again, and nothing in `clients` or `orders.customer_id` moves. Invented data.
 */
class ClaimRevocationTest extends TestCase
{
    use BuildsPhoneGroups;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function manager(): User
    {
        return User::factory()->fullAccess()->create(['name' => 'Марія Менеджер']);
    }

    private function userWith(array $powers): User
    {
        $role = (new CreateRole)(null, 'Тестова', $powers);

        return User::factory()->staff()->create(['role' => $role->code]);
    }

    public function test_the_card_shows_what_was_claimed_and_what_was_kept_back_and_a_referral_with_nothing_given(): void
    {
        $given = $this->clientRow('Одинак', '501110008');
        $this->orderOf($given);
        $this->orderOf($this->clientRow('Анна Перша', '501110005'));
        $other = $this->clientRow('Богдан Другий', '501110005');
        $this->orderOf($other);
        $account = $this->accountFor('named-account@example.test', 'Названий Акаунт');
        (new HistoryClaim)->claim($account, '0501110008');
        (new HistoryClaim)->claim($account, '0501110005');

        $mine = $this->actingAs($this->manager())->get(ClientResource::getUrl('view', ['record' => $given]))->assertOk()->getContent();
        $referral = $this->actingAs($this->manager())->get(ClientResource::getUrl('view', ['record' => $other]))->assertOk()->getContent();

        $this->assertStringContainsString('data-client-claims', $mine);
        $this->assertStringContainsString('named-account@example.test', $mine);
        $this->assertStringContainsString('1 рядків, 1 замовлень', $mine);
        $this->assertStringContainsString('віддано', $mine);
        $this->assertStringContainsString('different_people', $referral);
        $this->assertStringContainsString('нічого не віддано, чекає на менеджера', $referral);
        $this->assertStringContainsString('2 рядків, 2 замовлень', $referral);
    }

    public function test_a_number_nobody_claimed_says_so(): void
    {
        $client = $this->clientRow('Одинак', '501110008');

        $this->actingAs($this->manager())->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()->assertSee('За цим номером ніхто не привласнював історію.');
    }

    public function test_the_manager_takes_the_claim_back_and_the_account_loses_exactly_what_it_gave(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $order = $this->orderOf($row);
        $account = $this->accountFor();
        // the checkout's own link (P-425) on another row: an undo of the claim must leave it alone
        $own = $this->clientRow('Власний Рядок', '501110010');
        $ownOrder = $this->orderOf($own);
        DB::table('customer_account_client')->insert(['customer_account_id' => $account->id, 'client_id' => $own->id, 'claim_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        $claim = (new HistoryClaim)->claim($account, '0501110008')->claim;
        $this->assertSame($this->idsOf([$order, $ownOrder]), $this->cabinetOrderIds($account));
        $before = $this->untouchedNumbers();
        $manager = $this->manager();

        Livewire::actingAs($manager)->test(ViewClient::class, ['record' => $row->getKey()])
            ->assertActionVisible('revokeClaim')
            ->callAction('revokeClaim')
            ->assertNotified();

        $claim->refresh();
        $this->assertTrue($claim->isRevoked());
        $this->assertSame($manager->id, $claim->revoked_by_id);
        $this->assertSame([$ownOrder->id], $this->cabinetOrderIds($account), 'the claimed order is gone, the checkout\'s link stays');
        $this->assertSame(0, DB::table('customer_account_client')->where('claim_id', $claim->id)->count());
        $this->assertSame($before, $this->untouchedNumbers(), 'clients and orders.customer_id as numbers, before and after the undo');

        // the undo is on the card, with who and when, and the button is gone
        $html = $this->actingAs($manager)->get(ClientResource::getUrl('view', ['record' => $row]))->getContent();
        $this->assertStringContainsString('скасовано', $html);
        $this->assertStringContainsString('Марія Менеджер', $html);
        Livewire::actingAs($manager)->test(ViewClient::class, ['record' => $row->getKey()])->assertActionHidden('revokeClaim');

        // the same account cannot take it back by naming the number again, and the cabinet says the history is not complete
        $this->assertSame('repeat', (new HistoryClaim)->claim($account, '0501110008')->status);
        $this->assertSame([$ownOrder->id], $this->cabinetOrderIds($account));
        $this->assertTrue($claim->fresh()->isIncomplete());
    }

    public function test_revoking_twice_writes_nothing_the_second_time(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $this->orderOf($row);
        $claim = (new HistoryClaim)->claim($this->accountFor(), '0501110008')->claim;
        $first = $this->manager();
        $second = User::factory()->fullAccess()->create(['name' => 'Другий Менеджер']);

        $this->assertTrue(ClaimRevocation::revoke($claim, $first));
        $at = $claim->fresh()->revoked_at;
        $this->assertFalse(ClaimRevocation::revoke($claim, $second));

        $this->assertSame($first->id, $claim->fresh()->revoked_by_id, 'the first undo stands');
        $this->assertEquals($at, $claim->fresh()->revoked_at);
    }

    public function test_the_buyer_is_told_when_a_manager_took_the_history_back(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $this->orderOf($row);
        $account = $this->accountFor();
        $claim = (new HistoryClaim)->claim($account, '0501110008')->claim;
        ClaimRevocation::revoke($claim, $this->manager());

        $html = $this->actingAs($account, 'customer')->get($this->at('/account/'))->getContent();

        $this->assertStringContainsString('data-history-incomplete', $html);
        $this->assertStringContainsString('менеджер їх повернув', $html);
    }

    public function test_a_user_without_the_clients_power_neither_sees_the_card_nor_can_revoke(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $this->orderOf($row);
        $claim = (new HistoryClaim)->claim($this->accountFor(), '0501110008')->claim;
        $outsider = $this->userWith([Power::Orders]);

        $this->actingAs($outsider)->get(ClientResource::getUrl('view', ['record' => $row]))->assertForbidden();
        $this->assertFalse($outsider->can('revokeClaim', Client::find($row->id)));
        $this->assertFalse($claim->fresh()->isRevoked());

        $this->assertTrue($this->userWith([Power::Clients])->can('revokeClaim', Client::find($row->id)));
    }
}
