<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Customers\Claim\HistoryClaim;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use Laravel\Dusk\Browser;
use Tests\Concerns\BuildsPhoneGroups;
use Tests\DuskTestCase;

/**
 * P-431 asked for the waiting claims to be proved "by a screenshot", and the feature tests prove them by a real
 * request and by Livewire - which say the page answers and the action writes, but not that a manager can SEE the
 * list and REACH the two answers. That is what is asked here, in a real Chrome: the list carries the waiting
 * claim, and the button labelled "Віддати" opens its window rather than sitting dead.
 *
 * The screenshot is the point of the test, not a by-product: the card's acceptance names it.
 */
class ClaimsAwaitingTest extends DuskTestCase
{
    use BuildsPhoneGroups;

    public function test_the_manager_sees_the_waiting_claims_and_can_open_the_answer(): void
    {
        $anna = $this->clientRow('Анна Перша', '501110005');
        $this->orderOf($anna);
        $bohdan = $this->clientRow('Богдан Другий', '501110005');
        $this->orderOf($bohdan);
        $asker = $this->accountFor('waiting@example.test', 'Чекаюча Заявниця');
        (new HistoryClaim)->claim($asker, '0501110005', 'Анна Перша');

        $manager = User::factory()->fullAccess()->create(['name' => 'Марія Менеджер']);

        $this->browse(function (Browser $browser) use ($manager) {
            $this->viewport($browser, 1280, 900);
            $browser->loginAs($manager)
                ->visit(ClientResource::getUrl('claims'))
                ->waitForText('Чекаюча Заявниця')
                ->screenshot('claims-awaiting-1280');

            $browser->assertSee('Анна Перша')
                ->assertSee('Богдан Другий');

            // The window of an answer really opens from its button: Livewire can only say the action exists.
            $browser->press('Віддати')
                ->waitForText('Які рядки віддати', 10)
                ->assertSee('Чому')
                ->screenshot('claims-awaiting-hand-1280');
        });
    }
}
