<?php

namespace Tests\Feature\Deposits;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesDepositFixtures;
use Tests\TestCase;

/**
 * P-210: the order's status "Видано" and the issue of a thing are two ladders (P-84). The card says
 * how many things have really left, offers "Узяти заставу" only where TakeDeposit would not refuse,
 * and the refusal names the screen. Pages are fetched over real HTTP and the text is read as a person reads it.
 */
class TwoMeaningsOfIssuedTest extends TestCase
{
    use MakesDepositFixtures;
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->depositLocation();
        $this->manager = User::factory()->fullAccess()->create();
    }

    private function order(): Order
    {
        $client = Client::create(['name' => 'Іван Петренко', 'phone' => '+38 (067) 123-0001', 'phone_key' => '671230001', 'source_site' => 'prokat']);
        $line = ['product_id' => $this->depositProduct('p210', ['used' => 3800])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1];

        return (new CreateOrder)($this->manager, $client->id, null, [$line])->order->fresh();
    }

    private function page(Order $order): string
    {
        $html = $this->actingAs($this->manager)->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();

        return preg_replace('/\s+/u', ' ', html_entity_decode($html, ENT_QUOTES));
    }

    private function issueFirst(Order $order): void
    {
        $booking = RentalBooking::where('order_id', $order->id)->firstOrFail();
        CatalogueProduct::whereKey($booking->catalogue_product_id)->update(['tracks_units' => true]);
        $unit = FleetUnit::create([
            'catalogue_product_id' => $booking->catalogue_product_id, 'inventory_no' => 'P210-1', 'size' => 'M',
            'current_location_id' => $this->depositLocation()->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => now()->toDateString(),
        ]);
        (new IssueUnit(app(UnitAvailability::class)))($booking, $unit, $this->manager);
    }

    public function test_the_refusal_names_the_screen_and_the_action_in_full(): void
    {
        $this->assertSame(
            'Заставу беруть при видачі, а не раніше: з цього замовлення ще нічого не видано. Статус замовлення «Видано» речей не видає: їх видають на екрані «Видача й повернення», дією «Видати» в рядку броні. Після першої виданої речі беріть заставу.',
            DepositRefused::beforeIssue()->getMessage(),
        );
    }

    public function test_an_order_with_status_issued_and_nothing_on_hand_reads_unambiguously(): void
    {
        $order = $this->order();
        (new TransitionOrder)($order, OrderStatus::Issued, $this->manager);
        $order = $order->fresh();

        $text = $this->page($order);

        $this->assertStringContainsString('Видано речей: 0 з 1. Речі ще на полиці: статус замовлення їх не видає', $text);
        $this->assertStringContainsString('Видача речей', $text);
    }

    public function test_take_deposit_is_a_dead_button_with_the_reason_until_the_first_thing_is_issued_then_it_works(): void
    {
        $order = $this->order();

        $before = $this->page($order);
        $this->assertMatchesRegularExpression('/<button[^>]*data-deposit-take[^>]*disabled/', $before);
        $this->assertDoesNotMatchRegularExpression('/data-deposit-take[^>]*wire:click/', $before, 'a dead button has no click');
        $this->assertStringContainsString('Видати річ можна на екрані «Видача й повернення», дією «Видати» в рядку броні.', $before);

        $this->issueFirst($order);

        $after = $this->page($order);
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*data-deposit-take[^>]*disabled/', $after);
        $this->assertMatchesRegularExpression('/data-deposit-take wire:click="mountAction\(\'takeDeposit\'\)"/', $after);
        $this->assertStringNotContainsString('data-deposit-take-blocked', $after);
        $this->assertStringContainsString('Видано речей: 1 з 1', $after);
        $this->assertStringNotContainsString('Речі ще на полиці', $after);
        $this->assertSame(0, Deposit::count());
    }
}
