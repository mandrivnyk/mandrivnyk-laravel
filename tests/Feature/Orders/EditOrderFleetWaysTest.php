<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBookingEvent;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-239: a line whose booking is in the fleet says so on the form before "Save", and the refusal
 * names where to go. The rule itself (such a line is not edited here) is pinned in EditOrderTest.
 */
class EditOrderFleetWaysTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private CatalogueProduct $fleetProduct;

    private CatalogueProduct $freeProduct;

    private Location $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->fleetProduct = $this->product('fleet-tent', 'Намет у парку');
        $this->freeProduct = $this->product('free-tent', 'Намет вільний');
    }

    private function product(string $slug, string $name): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => 'uk', 'name' => $name]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $p->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250, 4 => 1500, 5 => 1700] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $p;
    }

    /** One of ours with a fleet line and a free line (the shape of order 1710 on dev). */
    private function mixed(): Order
    {
        $client = Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);
        $lines = array_map(fn ($p) => ['product_id' => $p->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1], [$this->fleetProduct, $this->freeProduct]);

        return (new CreateOrder)($this->manager, $client->id, null, $lines)->order->fresh();
    }

    private function itemOf(Order $order, CatalogueProduct $p): OrderItem
    {
        return OrderItem::where('order_id', $order->id)->where('catalogue_product_id', $p->id)->sole();
    }

    private function issue(OrderItem $item): void
    {
        RentalBookingEvent::create(['booking_id' => $item->rental_booking_id, 'location_id' => $this->shop->id, 'to_status' => 'issued', 'occurred_at' => now()]);
    }

    private function occupy(OrderItem $item): void
    {
        Occupancy::create([
            'catalogue_product_id' => $item->catalogue_product_id, 'location_id' => $this->shop->id, 'cause' => OccupancyCause::Booking,
            'booking_id' => $item->rental_booking_id, 'planned_from' => '2030-02-05', 'planned_to' => '2030-02-08',
        ]);
    }

    private function page(Order $order): string
    {
        return $this->actingAs($this->manager)->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk()->getContent();
    }

    private function say(callable $attempt): string
    {
        try {
            $attempt();
        } catch (OrderEditRefused $e) {
            return $e->getMessage();
        }
        $this->fail('refusal expected');
    }

    private function squash(string $html): string
    {
        return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));
    }

    public function test_the_refusal_names_both_ways_in_words(): void
    {
        $order = $this->mixed();
        $item = $this->itemOf($order, $this->fleetProduct);
        $this->issue($item);

        $text = $this->say(fn () => (new EditOrder)($this->manager, $order, [['item_id' => $item->id, 'product_id' => $this->fleetProduct->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-20', 'quantity' => 1]]));

        $this->assertStringContainsString('«Видача й повернення»', $text);
        $this->assertStringContainsString('«Продовжити»', $text);
        $this->assertStringContainsString('«Скасувати видачу»', $text);
        $this->assertStringContainsString('знову можна змінювати тут', $text);
    }

    public function test_the_form_warns_under_a_line_in_the_fleet_before_anything_is_saved_and_only_there(): void
    {
        $order = $this->mixed();
        $this->issue($this->itemOf($order, $this->fleetProduct));

        $html = $this->page($order);

        $this->assertSame(1, substr_count($html, 'data-line-in-fleet'), 'one warning: the free line has none');
        $this->assertStringContainsString(OrderEditRefused::fleetWarning(), $this->squash($html));
    }

    public function test_an_occupancy_alone_is_a_fact_of_the_fleet_too(): void
    {
        $order = $this->mixed();
        $this->occupy($this->itemOf($order, $this->fleetProduct));

        $this->assertSame(1, substr_count($this->page($order), 'data-line-in-fleet'));
    }

    public function test_a_line_without_fleet_facts_has_no_warning(): void
    {
        $order = $this->mixed();

        $html = $this->page($order);

        $this->assertStringNotContainsString('data-line-in-fleet', $html);
        $this->assertStringNotContainsString('Ця позиція вже в парку', $this->squash($html));
    }

    public function test_the_warning_and_the_refusal_share_one_text(): void
    {
        $order = $this->mixed();
        $item = $this->itemOf($order, $this->fleetProduct);
        $this->issue($item);

        $refusal = $this->say(fn () => (new EditOrder)($this->manager, $order, [['item_id' => $item->id, 'product_id' => $this->fleetProduct->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-20', 'quantity' => 1]]));

        $this->assertNotSame('', OrderEditRefused::FLEET_WAYS);
        $this->assertStringContainsString(OrderEditRefused::FLEET_WAYS, $refusal);
        $this->assertStringContainsString(OrderEditRefused::FLEET_WAYS, OrderEditRefused::fleetWarning());
    }

    public function test_the_free_line_of_the_same_order_still_edits(): void
    {
        $order = $this->mixed();
        $fleet = $this->itemOf($order, $this->fleetProduct);
        $free = $this->itemOf($order, $this->freeProduct);
        $this->issue($fleet);

        (new EditOrder)($this->manager, $order, [
            ['item_id' => $fleet->id, 'product_id' => $this->fleetProduct->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1],
            ['item_id' => $free->id, 'product_id' => $this->freeProduct->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-12', 'quantity' => 1],
        ]);

        $this->assertSame('2030-02-12', $free->fresh()->rentalBooking->date_to->toDateString());
    }

    /** The absolute number of queries one page open costs, with. */
    public function test_the_warning_costs_a_bounded_number_of_queries(): void
    {
        $order = $this->mixed();
        $this->issue($this->itemOf($order, $this->fleetProduct));
        $this->actingAs($this->manager);
        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk();
        $fleet = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'rental_booking_events'))->count();

        $this->assertSame(2, $fleet, 'one fleet query per saved line, nothing more');
    }
}
