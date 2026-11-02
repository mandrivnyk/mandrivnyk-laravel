<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Customers\Claim\ClaimProof;
use App\Modules\Customers\Claim\ClaimRevocation;
use App\Modules\Customers\Claim\HistoryClaim;
use App\Modules\Customers\Claim\ProvenClaim;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Orders\Numbering\OrderNumber;
use Laravel\Dusk\Browser;
use Tests\Concerns\BuildsPhoneGroups;
use Tests\DuskTestCase;

/**
 * P-432 in a real Chrome. A buyer misses a fact three times and is told on the page what to do (screenshot); the manager opens the
 * list of claims and finds the shut number there - with the exhausted account and the claim handed over automatically and taken
 * back - WITHOUT opening any client card (screenshot); he presses "open the number", and the buyer then tries again and gets the
 * history. The button is pressed in the browser, because Livewire can only say that the action exists.
 */
class ClaimsReopeningTest extends DuskTestCase
{
    use BuildsPhoneGroups;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    public function test_the_buyer_is_told_the_manager_sees_the_shut_number_in_the_list_and_opens_it(): void
    {
        $row = $this->clientRow('Одинак', '501110008');
        $orders = [$this->orderOf($row, '2022-05-01 10:00:00'), $this->orderOf($row, '2023-05-01 10:00:00')];
        $this->accountFor('orest@example.com', 'Орест Покупець');

        // an exhausted account and a claim handed over automatically and then taken back: the other two things the list must show
        $keys = ['501110011', '501110012', '501110013', '501110014'];
        $exhausted = $this->accountFor('exhausted@example.com', 'Вичерпала Межу');
        $proofs = [];
        foreach ($keys as $key) {
            $proofs[$key] = $this->orderOf($this->clientRow('Власник '.$key, $key));
        }
        $prove = new ProvenClaim;
        foreach ($proofs as $key => $order) {
            $prove->claim($exhausted, '0'.$key, null, ClaimProof::fromInput(OrderNumber::format($order->number), '', ''));
        }
        $solo = $this->clientRow('Одинак Другий', '501110020');
        $this->orderOf($solo);
        $gave = $this->accountFor('gave@example.com', 'Отримала Автоматично');
        $manager = User::factory()->fullAccess()->create(['name' => 'Марія Менеджер']);
        ClaimRevocation::revoke((new HistoryClaim)->claim($gave, '0501110020')->claim, $manager);

        $this->browse(function (Browser $buyer) use ($orders, $manager) {
            $buyer->resize(1280, 900);
            $buyer->visit(self::ORIGIN.'/')->driver->manage()->deleteAllCookies();
            $buyer->visit(self::ORIGIN.'/account/login/')->type('#account-email', 'orest@example.com')->type('#account-password', 'correct-horse-9')
                ->press('Увійти')->waitForText('Вітаємо');

            for ($i = 1; $i <= 3; $i++) {
                $buyer->visit(self::ORIGIN.'/account/claim/')->type('#account-phone', '0501110008')->type('#account-claim-order', '9000'.$i)
                    ->pressClearOfTheBar('Знайти')->waitFor('[data-claim-fact-error]');
            }
            $buyer->visit(self::ORIGIN.'/account/claim/')->assertVisible('[data-claim-closed="locked"]')
                ->assertSee('Це не означає, що історії немає')->assertSee('контакти вгорі сторінки')->screenshot('claim-closed-buyer-1280');

            $staff = $buyer; // one browser: the buyer stays signed in on his own guard while the manager signs in on the other
            $staff->resize(1280, 1100);
            $staff->loginAs($manager)->visit(ClientResource::getUrl('claims'))->waitForText('Номери, закриті для акаунта')
                ->assertSee('Орест Покупець')->assertSee('номер замкнено: три хибні факти')
                ->assertSee('Вичерпала Межу')->assertSee('вичерпано межу: понад три різні номери')
                ->assertSee('Отримала Автоматично')->assertSee('скасовано')
                ->assertVisible('[data-open-number]')->assertVisible('[data-reinstate]')
                ->screenshot('claims-list-closed-1280');

            $staff->press('Відчинити номер')->waitForText('Відчинити номер для акаунта', 10)->screenshot('claims-open-modal-1280');
            $staff->click('.fi-modal-footer-actions button[type="submit"]')->waitForText('Номер відчинено', 10);

            $buyer->visit(self::ORIGIN.'/account/claim/')->assertMissing('[data-claim-closed]')
                ->type('#account-phone', '0501110008')->type('#account-claim-order', OrderNumber::format($orders[0]->number))
                ->pressClearOfTheBar('Знайти')->waitFor('[data-claim-status]')
                ->assertSee('Знайшли ваші замовлення за цим номером')->assertSee(OrderNumber::format($orders[1]->number))
                ->screenshot('claim-reopened-buyer-1280');
        });
    }
}
