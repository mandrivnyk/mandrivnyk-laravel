<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientEvent;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\TakeOrderDeposit;
use App\Modules\Rental\Deposit\DepositTaking;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\RentalBooking;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\MakesDepositFixtures;
use Tests\DuskTestCase;

/**
 * P-683: the three places P-680 left in Ukrainian or English, in a real Chrome, in German and in English: the
 * journal of a client (the card and the screen of journals, with a unit line), the refusal to cancel a booking and
 * the refusal to take a second deposit with the list of what is already held.
 *
 * NOT covered, and named in the card's report: the state words of a unit line (`FleetUnitStatus::label()`) and the
 * booking journal's own lines are other places and still read Ukrainian on this screen.
 *
 * Words are spelled out (not asked of `__()`): a test that asked the translator would agree with any answer. Data
 * stays as typed - the client's name, the document kind, the digits of a sum - so the check is on the WORDS.
 */
class AdminJournalAndRefusalWordsTest extends DuskTestCase
{
    use CreatesRealOrder;
    use MakesDepositFixtures;

    /** The button of an action, found by the action it mounts: its label is in the language under test and on a table row it is an icon. */
    private function mount(Browser $browser, string $action): void
    {
        $js = <<<'JS'
            const hit = [...document.querySelectorAll('[wire\\:click]')].find(e => e.getAttribute('wire:click').includes("mountAction('ACTION'"));
            if (!hit) { return false; } hit.click(); return true;
            JS;
        $this->assertTrue($browser->script(str_replace('ACTION', $action, $js))[0], "no button mounts {$action}");
    }

    public function test_the_journal_and_the_two_refusals_speak_the_language_of_the_panel(): void
    {
        $manager = User::factory()->fullAccess()->create(['name' => 'Марія Менеджер']);

        $client = Client::create(['name' => 'Іван Тестовий', 'phone' => '+38 (050) 000-00-01', 'phone_key' => '500000001', 'source_site' => 'prokat']);
        ClientEvent::create(['client_id' => $client->id, 'actor_id' => $manager->id, 'field' => 'name', 'old_value' => null, 'new_value' => 'Іван Тестовий', 'occurred_at' => now()]);
        ClientEvent::create(['client_id' => $client->id, 'actor_id' => null, 'field' => 'phone', 'old_value' => '+38 (050) 000-00-01', 'new_value' => '+38 (067) 111-22-33', 'occurred_at' => now()->subMinute()]);

        $location = $this->depositLocation();
        $tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
        $unit = FleetUnit::create(['catalogue_product_id' => $tent->id, 'inventory_no' => 'T-1', 'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01']);
        $booking = RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $tent->id, 'quantity' => 1, 'date_from' => '2030-10-05', 'date_to' => '2030-10-07',
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1, 'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
        ]);
        app(IssueUnit::class)($booking, $unit, $manager);
        $booking->update(['status' => BookingStatus::Paid]);

        $depositClient = Client::create(['name' => 'Петро Заставний', 'phone' => '+38 (067) 123-0001', 'phone_key' => '671230001', 'source_site' => 'prokat']);
        $line = ['product_id' => $this->depositProduct('set1', ['used' => 3700])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1];
        $order = $this->markIssued((new CreateOrder)($manager, $depositClient->id, null, [$line])->order->fresh());
        (new TakeOrderDeposit)($order, DepositTaking::CashAndDocument, $manager, 1850, 'Паспорт');

        $words = [
            'de' => ['cancel' => 'Buchung stornieren', 'kind' => 'Wessen Absage', 'title' => 'Nicht storniert', 'refusal' => 'wird nicht storniert', 'take' => 'Kaution nehmen', 'taken' => 'Kaution nicht genommen', 'list' => 'Bargeld 1 850', 'held' => 'unterwegs', 'journalField' => 'Name: leer', 'unit' => 'Ausgegeben:'],
            'en' => ['cancel' => 'Cancel the booking', 'kind' => 'Whose refusal', 'title' => 'Not cancelled', 'refusal' => 'is not cancelled', 'take' => 'Take a deposit', 'taken' => 'Deposit not taken', 'list' => 'Cash 1 850', 'held' => 'out', 'journalField' => 'Name: empty', 'unit' => 'Issued:'],
        ];

        foreach ($words as $locale => $w) {
            $manager->forceFill(['locale' => $locale])->save();

            $this->browse(function (Browser $browser) use ($manager, $locale, $w, $client, $order) {
                $browser->resize(1400, 1100)->loginAs($manager);

                // 1. the card of the client: the journal block.
                $browser->visit(ClientResource::getUrl('view', ['record' => $client]))->pause(900);
                $browser->assertPresent('[data-client-journal]');
                $browser->assertSee($w['journalField'])->assertSee($locale === 'de' ? 'Telefon' : 'Phone');
                $browser->assertDontSee('порожньо')->assertDontSee('з оболонки сервера');
                $browser->screenshot('p683-'.$locale.'-client-journal');

                // 2. the screen of journals: the unit line (event word) and the client line.
                $browser->visit('/admin/journal')->pause(1200);
                $browser->assertSee($w['unit'])->assertDontSee('порожньо')->assertDontSee('з оболонки сервера');
                $browser->screenshot('p683-'.$locale.'-journals');

                // 3. the refusal to cancel (the booking is `paid` and holds an issued unit).
                $browser->visit('/admin/booking-issuance?filters[status][value]=paid')->pause(1200);
                $this->mount($browser, 'cancel');
                $browser->pause(800);
                $browser->select('.fi-modal-window select', 'client')->type('.fi-modal-window textarea', 'x');
                $browser->click('.fi-modal-footer-actions button[type="submit"]')->waitForText($w['title'], 10);
                $browser->assertSee($w['refusal'])->assertDontSee('не скасовується');
                $browser->screenshot('p683-'.$locale.'-cancel-refused');

                // 4. the refusal to take a second deposit, with the list.
                $browser->visit(OrderResource::getUrl('view', ['record' => $order]))->pause(1200);
                $this->mount($browser, 'takeDeposit');
                $browser->pause(800);
                $browser->select('.fi-modal-window select', 'cash_document');
                $browser->pause(800)->type('.fi-modal-window input[type=number]', '1850')->type('.fi-modal-window input[type=text]', 'Паспорт');
                $browser->click('.fi-modal-footer-actions button[type="submit"]')->waitForText($w['taken'], 10);
                $browser->assertSee($w['list'])->assertSee($w['held'])->assertDontSee('За цим замовленням уже взято')->assertDontSee('на руках)');
                $browser->screenshot('p683-'.$locale.'-deposit-refused');
            });
        }
    }
}
