<?php

namespace Tests\Feature\Delivery;

use App\Models\User;
use App\Modules\Orders\Actions\DeliveryCorrection;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Support\Delivery\FakeCarrier;
use Tests\TestCase;

/**
 * P-368: the checkout keeps the carrier's keys of what the visitor PICKED from the list (`delivery_city_ref`, `delivery_branch_ref`).
 * What is held, each by a test that goes red when it is broken:
 *
 * 1. A pick from the list puts both keys into the order (three orders); typed text leaves both empty and goes through all the same.
 * 2. Two branches of one city with the same name (none in the real directory, 0 of 15 166, measured 2026-10-19): a pick of either
 *    carries ITS OWN key. The marking of ambiguity is gone from the server; a pick needs none, the key says which one.
 * 3. The checkout never asks the carrier - not in the request, not in a queue - and never refuses: an empty directory and a full one.
 * 4. The manager reads "уточнено зі списку Нової Пошти" on the card, never the key; a hand edit keeps a key while the text it
 *    belongs to stays and drops it when the text changes.
 */
class NovaPoshtaOrderKeysTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const KYIV = '8d5a980d-391c-11dd-90d9-001a92567626';

    private const LVIV = 'db5c88f5-391c-11dd-90d9-001a92567626';

    private const ODESA = 'db5c88d0-391c-11dd-90d9-001a92567626';

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        config(['services.nova_poshta.key' => 'ZZ-NP-KEY-368']);
        Http::preventStrayRequests();

        Location::create(['code' => 'np', 'name' => 'Np', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->product('np-bag');
        $product = CatalogueProduct::query()->where('slug', 'np-bag')->firstOrFail();
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
    }

    private function uuid(int $n): string
    {
        return sprintf('00000000-0000-0000-0000-%012d', $n);
    }

    private function row(int $n, string $cityRef, string $city, string $area, int $number, string $name, string $address): array
    {
        return [
            'Ref' => $this->uuid($n), 'CityRef' => $cityRef, 'CityDescription' => $city, 'SettlementAreaDescription' => $area, 'Number' => (string) $number,
            'Description' => $name, 'ShortAddress' => $address, 'CategoryOfWarehouse' => 'Branch', 'WarehouseStatus' => 'Working',
        ];
    }

    /** Three cities with a branch each, and Kyiv with two branches that show the very same name. */
    private function load(): void
    {
        $rows = [
            $this->row(1, self::KYIV, 'Київ', 'Київська', 7, 'Відділення №7', 'Київ, вул. Перша, 1'),
            $this->row(2, self::KYIV, 'Київ', 'Київська', 8, 'Відділення №7', 'Київ, вул. Друга, 2'),
            $this->row(3, self::LVIV, 'Львів', 'Львівська', 5, 'Відділення №5', 'Львів, вул. Тестова, 5'),
            $this->row(4, self::ODESA, 'Одеса', 'Одеська', 9, 'Відділення №9', 'Одеса, вул. Тестова, 9'),
        ];
        $this->carrier(FakeCarrier::answering($rows));
        $this->assertSame(0, Artisan::call('nova-poshta:load'), Artisan::output());
        // From here the carrier is down: whatever asks it fails, and every try is recorded.
        $this->carrier(fn () => Http::response('down', 503));
    }

    private function carrier(mixed $answer): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(['api.novaposhta.ua/*' => $answer]);
    }

    private function place(array $delivery): Order
    {
        $this->flushSession();
        $this->post($this->at('/cart/add/'), ['product' => 'np-bag', 'from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => 1])->assertRedirect();
        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), $delivery)->assertStatus(303)->assertRedirect($this->at('/checkout/confirm/'));
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));

        return Order::query()->where('channel', 'site')->latest('id')->firstOrFail();
    }

    private function keys(Order $order): array
    {
        $order = $order->fresh();

        return [$order->delivery_city_ref, $order->delivery_branch_ref];
    }

    public function test_three_orders_picked_from_the_list_carry_both_keys(): void
    {
        $this->load();
        $picks = [[self::KYIV, $this->uuid(1)], [self::LVIV, $this->uuid(3)], [self::ODESA, $this->uuid(4)]];

        foreach ($picks as [$cityRef, $branchRef]) {
            $order = $this->place(['method' => 'nova_poshta', 'city' => 'ки', 'branch_name' => 'щось', 'city_ref' => $cityRef, 'branch_ref' => $branchRef]);

            $this->assertSame([$cityRef, $branchRef], $this->keys($order));
        }
        $this->assertSame(3, Order::query()->whereNotNull('delivery_city_ref')->whereNotNull('delivery_branch_ref')->count());
    }

    public function test_typed_text_carries_no_keys_and_goes_through_all_the_same(): void
    {
        $this->load();

        $order = $this->place(['method' => 'nova_poshta', 'city' => 'Київ', 'branch_name' => 'Відділення №7', 'branch_address' => 'десь']);

        $this->assertSame([null, null], $this->keys($order));
        $this->assertSame(['Київ', 'Відділення №7', 'десь'], [$order->delivery_city, $order->delivery_branch_name, $order->delivery_branch_address]);
    }

    public function test_a_key_the_directory_does_not_know_is_not_kept_and_a_branch_of_another_city_leaves_only_the_city(): void
    {
        $this->load();

        $made = $this->place(['method' => 'nova_poshta', 'city' => 'Мій', 'branch_name' => 'Моє', 'city_ref' => $this->uuid(999), 'branch_ref' => $this->uuid(1)]);
        $this->assertSame([null, null], $this->keys($made));

        $other = $this->place(['method' => 'nova_poshta', 'city' => 'x', 'branch_name' => 'Моє', 'city_ref' => self::KYIV, 'branch_ref' => $this->uuid(3)]);
        $this->assertSame([self::KYIV, null], $this->keys($other));
    }

    public function test_the_keys_belong_to_the_nova_poshta_way_alone(): void
    {
        $this->load();

        foreach ([['method' => 'address', 'city' => 'Харків', 'address' => 'вул. Дослідна, 5'], ['method' => 'pickup']] as $way) {
            $order = $this->place($way + ['city_ref' => self::KYIV, 'branch_ref' => $this->uuid(1)]);

            $this->assertSame([null, null], $this->keys($order), $way['method']);
        }
    }

    public function test_a_pick_between_two_branches_of_one_name_carries_its_own_key(): void
    {
        $this->load();

        $first = $this->place(['method' => 'nova_poshta', 'city_ref' => self::KYIV, 'branch_ref' => $this->uuid(1)]);
        $second = $this->place(['method' => 'nova_poshta', 'city_ref' => self::KYIV, 'branch_ref' => $this->uuid(2)]);

        $this->assertSame([self::KYIV, $this->uuid(1)], $this->keys($first));
        $this->assertSame([self::KYIV, $this->uuid(2)], $this->keys($second));
        $this->assertSame(['Відділення №7', 'Київ, вул. Перша, 1'], [$first->delivery_branch_name, $first->delivery_branch_address]);
        $this->assertSame(['Відділення №7', 'Київ, вул. Друга, 2'], [$second->delivery_branch_name, $second->delivery_branch_address]);

        // The same name TYPED has no key: the text stays as it arrived and the manager reads it.
        $typed = $this->place(['method' => 'nova_poshta', 'city' => 'Київ', 'branch_name' => 'Відділення №7']);
        $this->assertSame([null, null], $this->keys($typed));

        $list = $this->get($this->at('/nova-poshta/branches/?city='.self::KYIV))->assertOk()->json('data');
        $this->assertArrayNotHasKey('ambiguous', $list[0], 'the server no longer marks ambiguity');
        $this->assertSame([$this->uuid(1), $this->uuid(2)], array_column($list, 'ref'), 'both rows are offered with their own keys');
    }

    public function test_going_back_to_the_delivery_step_keeps_the_pick(): void
    {
        $this->load();
        $this->flushSession();
        $this->post($this->at('/cart/add/'), ['product' => 'np-bag', 'from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => 1])->assertRedirect();
        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'nova_poshta', 'city_ref' => self::LVIV, 'branch_ref' => $this->uuid(3)])->assertStatus(303);

        $this->get($this->at('/checkout/delivery/'))->assertOk()
            ->assertSee('name="city_ref" value="'.self::LVIV.'"', false)->assertSee('name="branch_ref" value="'.$this->uuid(3).'"', false);
    }

    public function test_the_checkout_never_asks_the_carrier_and_never_queues_anything_for_it(): void
    {
        $this->load();
        Queue::fake();
        Bus::fake();

        $this->place(['method' => 'nova_poshta', 'city_ref' => self::KYIV, 'branch_ref' => $this->uuid(2)]);
        $this->place(['method' => 'nova_poshta', 'city' => 'Де завгодно', 'branch_name' => 'Яке завгодно']);
        $this->get($this->at('/checkout/delivery/'));

        Http::assertNothingSent();
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
    }

    public function test_the_checkout_does_not_refuse_with_an_empty_directory_or_with_a_full_one(): void
    {
        $this->carrier(fn () => Http::response('down', 503));
        $placed = [];

        // Empty: nothing was ever loaded. A pick that arrives anyway (a stale page) picks nothing and the text stays.
        $placed[] = $this->place(['method' => 'nova_poshta', 'city' => 'Чернівці', 'branch_name' => 'Відділення 7']);
        $placed[] = $this->place(['method' => 'nova_poshta', 'city' => 'Чернівці', 'branch_name' => 'Відділення 7', 'city_ref' => self::KYIV, 'branch_ref' => $this->uuid(1)]);
        $this->assertSame([[null, null], [null, null]], array_map(fn (Order $o) => $this->keys($o), $placed));
        $this->assertSame(2, Order::query()->where('channel', 'site')->count());

        // Full: the same typed order and a picked one.
        $this->load();
        $placed[] = $this->place(['method' => 'nova_poshta', 'city' => 'Чернівці', 'branch_name' => 'Відділення 7']);
        $placed[] = $this->place(['method' => 'nova_poshta', 'city_ref' => self::LVIV, 'branch_ref' => $this->uuid(3)]);

        $this->assertSame(4, Order::query()->where('channel', 'site')->count());
        $this->assertSame([[null, null], [null, null], [null, null], [self::LVIV, $this->uuid(3)]], array_map(fn (Order $o) => $this->keys($o), $placed));
        Http::assertNothingSent();
    }

    public function test_the_manager_reads_that_the_choice_was_made_from_the_list_and_never_the_key(): void
    {
        $this->load();
        $picked = $this->place(['method' => 'nova_poshta', 'city_ref' => self::KYIV, 'branch_ref' => $this->uuid(1)]);
        $typed = $this->place(['method' => 'nova_poshta', 'city' => 'Київ', 'branch_name' => 'Відділення №7']);

        $card = OrderCardPresenter::delivery($picked->fresh());
        $this->assertSame('уточнено зі списку Нової Пошти', $card['rows']['Вибір']);
        $this->assertSame('Відділення №7', $card['rows']['Відділення'], 'the name stays the main thing');
        $this->assertStringNotContainsString($this->uuid(1), json_encode($card, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('Вибір', OrderCardPresenter::delivery($typed->fresh())['rows']);
    }

    public function test_a_hand_edit_keeps_a_key_while_its_text_stays_and_drops_it_when_the_text_changes(): void
    {
        $this->load();
        $order = $this->place(['method' => 'nova_poshta', 'city_ref' => self::KYIV, 'branch_ref' => $this->uuid(1)]);
        $edit = fn (DeliveryCorrection $to) => (new EditOrder)(User::factory()->fullAccess()->create(), $order->fresh(), $this->lines($order), delivery: $to);

        // Only the branch address is corrected: both texts that the keys belong to are as they were.
        $edit(new DeliveryCorrection(DeliveryMethod::NovaPoshtaBranch, 'Київ', 'Відділення №7', 'Київ, вул. Нова, 9'));
        $this->assertSame([self::KYIV, $this->uuid(1)], $this->keys($order));
        $this->assertSame('Київ, вул. Нова, 9', $order->fresh()->delivery_branch_address);

        // The branch is renamed by hand: its key no longer says what the text says, the city's still does.
        $edit(new DeliveryCorrection(DeliveryMethod::NovaPoshtaBranch, 'Київ', 'Відділення №99', 'Київ, вул. Нова, 9'));
        $this->assertSame([self::KYIV, null], $this->keys($order));

        // Switched to an address delivery: no key stays.
        $edit(new DeliveryCorrection(DeliveryMethod::Address, 'Київ', null, null, 'вул. Лісова 3'));
        $this->assertSame([null, null], $this->keys($order));
    }

    public function test_a_correction_without_keys_says_nothing_of_them_and_one_with_keys_carries_them(): void
    {
        $correction = new DeliveryCorrection(DeliveryMethod::NovaPoshtaBranch, 'Київ', 'Відділення 5', 'вул. Хрещатик 1');

        $this->assertFalse($correction->saysRefs());
        $this->assertNull($correction->columns()['delivery_city_ref']);
        $this->assertNull($correction->columns()['delivery_branch_ref']);
        $this->assertSame('a', (new DeliveryCorrection(DeliveryMethod::NovaPoshtaBranch, 'К', 'В', null, null, 'a'))->columns()['delivery_city_ref']);
    }

    /** @return list<array<string, mixed>> */
    private function lines(Order $order): array
    {
        return OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map(fn ($i) => [
            'item_id' => $i->id, 'product_id' => $i->catalogue_product_id,
            'date_from' => $i->rentalBooking->date_from->toDateString(), 'date_to' => $i->rentalBooking->date_to->toDateString(),
            'quantity' => (int) $i->quantity,
        ])->all();
    }
}
