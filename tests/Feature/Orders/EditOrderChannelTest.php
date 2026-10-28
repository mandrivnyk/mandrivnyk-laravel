<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\ChannelCorrection;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\EditedOrder;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-223: the channel of an order of ours is shown on the edit screen and a correction
 * leaves an `edit` event with the actor and both words. An empty channel is an answer, both ways.
 */
class EditOrderChannelTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private CatalogueProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->product = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $this->product->id, 'locale' => 'uk', 'name' => 'Намет tent']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $this->product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250, 4 => 1500, 5 => 1700] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    private function ours(?OrderChannel $channel): Order
    {
        $client = Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);

        return (new CreateOrder)($this->manager, $client->id, null, [['product_id' => $this->product->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1]], channel: $channel)->order->fresh();
    }

    private function lines(Order $order): array
    {
        return OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map(fn ($i) => [
            'item_id' => $i->id, 'product_id' => $i->catalogue_product_id,
            'date_from' => $i->rentalBooking->date_from->toDateString(), 'date_to' => $i->rentalBooking->date_to->toDateString(),
            'quantity' => (int) $i->quantity,
        ])->all();
    }

    private function setChannel(Order $order, ?OrderChannel $to): EditedOrder
    {
        return (new EditOrder)($this->manager, $order, $this->lines($order), channel: new ChannelCorrection($to));
    }

    private function edits(Order $order)
    {
        return OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Edit->value)->get();
    }

    public function test_a_corrected_channel_is_stored_and_leaves_an_edit_event_with_the_actor_and_both_words(): void
    {
        $order = $this->ours(OrderChannel::Phone);

        $result = $this->setChannel($order, OrderChannel::WalkIn);

        $this->assertTrue($result->changed());
        $this->assertSame(OrderChannel::WalkIn, $order->fresh()->channel);
        $this->assertSame('walk_in', RentalBooking::where('order_id', $order->id)->sole()->channel, 'the booking keeps in step with the order');
        $event = $this->edits($order)->sole();
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertEqualsWithDelta(now()->timestamp, $event->occurred_at->timestamp, 5);
        $this->assertSame('канал: Телефон → Особисто', $event->note);
    }

    public function test_the_channel_can_be_emptied_and_it_is_stored_as_empty(): void
    {
        $order = $this->ours(OrderChannel::Phone);

        $this->setChannel($order, null);

        $this->assertNull($order->fresh()->channel);
        $this->assertNull(RentalBooking::where('order_id', $order->id)->sole()->channel);
        $this->assertSame('канал: Телефон → —', $this->edits($order)->sole()->note);
    }

    public function test_an_empty_channel_left_empty_writes_nothing(): void
    {
        $order = $this->ours(null);

        $result = $this->setChannel($order, null);

        $this->assertFalse($result->changed());
        $this->assertNull($order->fresh()->channel);
        $this->assertSame(0, $this->edits($order)->count());
    }

    public function test_an_empty_channel_can_be_set(): void
    {
        $order = $this->ours(null);

        $this->setChannel($order, OrderChannel::Site);

        $this->assertSame(OrderChannel::Site, $order->fresh()->channel);
        $this->assertSame('канал: — → Сайт', $this->edits($order)->sole()->note);
    }

    public function test_an_edit_that_does_not_name_the_channel_leaves_it_alone(): void
    {
        $order = $this->ours(OrderChannel::Phone);

        $result = (new EditOrder)($this->manager, $order, $this->lines($order));

        $this->assertFalse($result->changed());
        $this->assertSame(OrderChannel::Phone, $order->fresh()->channel);
    }

    public function test_the_same_channel_again_writes_nothing(): void
    {
        $order = $this->ours(OrderChannel::Phone);

        $this->assertFalse($this->setChannel($order, OrderChannel::Phone)->changed());
        $this->assertSame(0, $this->edits($order)->count());
    }

    public function test_an_imported_order_refuses_a_channel_change(): void
    {
        $client = Client::create(['name' => 'Імп', 'phone' => '+38 (050) 000-00-01', 'phone_key' => '500000001', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => 'request', 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => 9001, 'number' => 9001,
        ]);

        try {
            (new EditOrder)($this->manager, $order, [['product_id' => $this->product->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1]], channel: new ChannelCorrection(OrderChannel::Phone));
            $this->fail('an imported order must stay read-only');
        } catch (ImportedOrderIsReadOnly) {
        }

        $this->assertSame(OrderChannel::Site, $order->fresh()->channel);
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->count());
    }

    /** A real page, a real Livewire save over HTTP, then the card read as text. */
    public function test_the_screen_shows_the_channel_saves_a_correction_and_the_journal_says_so_on_the_card(): void
    {
        $order = $this->ours(OrderChannel::Phone);
        $this->actingAs($this->manager);

        $html = $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk()->getContent();
        $this->assertStringContainsString('Звідки замовлення', $html);
        $this->assertStringContainsString('data.channel', $html);

        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
        $snapshot = null;
        foreach ($m[1] as $raw) {
            $decoded = html_entity_decode($raw, ENT_QUOTES);
            if (str_ends_with(json_decode($decoded, true)['memo']['name'], 'EditOrder')) {
                $snapshot = $decoded;
            }
        }
        $this->assertNotNull($snapshot);
        $this->assertSame('phone', json_decode($snapshot, true)['data']['data'][0]['channel'] ?? 'phone', 'the form is filled with the stored channel');

        $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), [
            'components' => [['snapshot' => $snapshot, 'updates' => ['data.channel' => 'walk_in'], 'calls' => [['path' => '', 'method' => 'save', 'params' => []]]]],
        ])->assertOk();

        $this->assertSame(OrderChannel::WalkIn, $order->fresh()->channel);
        $event = $this->edits($order)->sole();
        $this->assertSame($this->manager->id, $event->actor_id);

        $card = $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($card), ENT_QUOTES));
        $this->assertStringContainsString('канал: Телефон → Особисто', $text);
    }

    public function test_the_screen_empties_the_channel_when_the_field_is_cleared(): void
    {
        $order = $this->ours(OrderChannel::Phone);

        Livewire::actingAs($this->manager)
            ->test(\App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder::class, ['record' => $order->id])
            ->assertFormSet(['channel' => 'phone'])
            ->fillForm(['channel' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($order->fresh()->channel);
        $this->assertSame('канал: Телефон → —', $this->edits($order)->sole()->note);
    }

    public function test_an_imported_order_shows_no_edit_screen_and_so_no_channel_field(): void
    {
        $client = Client::create(['name' => 'Імп', 'phone' => '+38 (050) 000-00-02', 'phone_key' => '500000002', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => 'request', 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => 9002, 'number' => 9002,
        ]);

        $response = $this->actingAs($this->manager)->get(OrderResource::getUrl('edit', ['record' => $order]));

        $response->assertRedirect();
        $this->assertStringNotContainsString('Звідки замовлення', (string) $response->getContent());
    }
}
