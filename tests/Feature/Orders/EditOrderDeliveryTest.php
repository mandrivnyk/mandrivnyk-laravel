<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Filament\PhoneShape;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\DeliveryCorrection;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder as EditOrderPage;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-269: delivery is typed into the order form (it is a fact of the order, P-70), the
 * fields follow the method, the journal names what changed, and the sum never moves.
 */
class EditOrderDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private CatalogueProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->product = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $this->product->id, 'locale' => 'uk', 'name' => 'Намет tent']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $this->product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250, 4 => 1500, 5 => 1700] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    private function ours(): Order
    {
        $client = Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);

        return (new CreateOrder)($this->manager, $client->id, null, [['product_id' => $this->product->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1]])->order->fresh();
    }

    private function lines(Order $order): array
    {
        return OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map(fn ($i) => [
            'item_id' => $i->id, 'product_id' => $i->catalogue_product_id,
            'date_from' => $i->rentalBooking->date_from->toDateString(), 'date_to' => $i->rentalBooking->date_to->toDateString(),
            'quantity' => (int) $i->quantity,
        ])->all();
    }

    private function deliver(Order $order, DeliveryCorrection $to)
    {
        return (new EditOrder)($this->manager, $order, $this->lines($order), delivery: $to);
    }

    private function edits(Order $order)
    {
        return OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Edit->value)->get();
    }

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', trim(strip_tags(html_entity_decode($html, ENT_QUOTES))));
    }

    private function np(): DeliveryCorrection
    {
        return new DeliveryCorrection(DeliveryMethod::NovaPoshtaBranch, 'Київ', 'Відділення 5', 'вул. Хрещатик 1', 'не повинно зберегтись');
    }

    public function test_a_branch_is_stored_with_only_the_fields_of_its_method_and_the_journal_says_what(): void
    {
        $order = $this->ours();

        $result = $this->deliver($order, $this->np());

        $this->assertTrue($result->changed());
        $fresh = $order->fresh();
        $this->assertSame(DeliveryMethod::NovaPoshtaBranch, $fresh->delivery_method);
        $this->assertSame(['Київ', 'Відділення 5', 'вул. Хрещатик 1', null], [$fresh->delivery_city, $fresh->delivery_branch_name, $fresh->delivery_branch_address, $fresh->delivery_address]);
        $event = $this->edits($order)->sole();
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame('доставка: не вказано → Відділення Нової Пошти, Київ, Відділення 5, вул. Хрещатик 1', $event->note);
    }

    public function test_an_address_delivery_keeps_city_and_address_and_drops_the_branch(): void
    {
        $order = $this->ours();

        $this->deliver($order, new DeliveryCorrection(DeliveryMethod::Address, 'Буча', 'x', 'y', 'вул. Лісова 3'));

        $fresh = $order->fresh();
        $this->assertSame(['Буча', null, null, 'вул. Лісова 3'], [$fresh->delivery_city, $fresh->delivery_branch_name, $fresh->delivery_branch_address, $fresh->delivery_address]);
    }

    public function test_pickup_keeps_no_address_even_if_one_was_typed_before_the_method_was_switched(): void
    {
        $order = $this->ours();
        $this->deliver($order, $this->np());

        $this->deliver($order->fresh(), new DeliveryCorrection(DeliveryMethod::Pickup, 'Київ', 'Відділення 5', 'вул. Хрещатик 1', 'вул. Лісова 3'));

        $fresh = $order->fresh();
        $this->assertSame(DeliveryMethod::Pickup, $fresh->delivery_method);
        $this->assertSame([null, null, null, null], [$fresh->delivery_city, $fresh->delivery_branch_name, $fresh->delivery_branch_address, $fresh->delivery_address]);
        $this->assertSame('доставка: Відділення Нової Пошти, Київ, Відділення 5, вул. Хрещатик 1 → Самовивіз', $this->edits($order)->sortBy('id')->last()->note);
    }

    public function test_emptying_the_method_means_not_recorded_and_not_pickup(): void
    {
        $order = $this->ours();
        $this->deliver($order, $this->np());

        $this->deliver($order->fresh(), new DeliveryCorrection(null, 'Київ'));

        $this->assertNull($order->fresh()->delivery_method);
        $this->assertNull($order->fresh()->delivery_city);
        $this->assertStringEndsWith('→ не вказано', $this->edits($order)->sortBy('id')->last()->note);
    }

    public function test_the_same_delivery_again_and_an_untouched_delivery_write_nothing(): void
    {
        $order = $this->ours();
        $this->deliver($order, $this->np());
        $before = $this->edits($order)->count();

        $this->assertFalse($this->deliver($order->fresh(), $this->np())->changed());
        $this->assertFalse((new EditOrder)($this->manager, $order->fresh(), $this->lines($order))->changed());
        $this->assertFalse($this->deliver($this->ours(), new DeliveryCorrection(null))->changed(), 'empty over empty');
        $this->assertSame($before, $this->edits($order)->count());
    }

    public function test_delivery_never_enters_the_sum_and_shipping_amount_stays_as_it_was(): void
    {
        $order = $this->ours();
        // A non-zero figure, so that a sum which started to add it would show.
        $order->forceFill(['shipping_amount' => '150'])->save();
        $order = $order->fresh();
        $total = (string) $order->total_amount;

        $this->deliver($order, $this->np());

        $fresh = $order->fresh();
        $this->assertSame($total, (string) $fresh->total_amount);
        $this->assertSame('150.0000', (string) $fresh->shipping_amount);
        $this->assertSame(0, bccomp($total, (string) OrderItem::where('order_id', $order->id)->sum('total_price'), 4), 'total is still the items less the discount');
    }

    public function test_the_form_shows_only_the_fields_of_the_chosen_method(): void
    {
        $order = $this->ours();
        $page = Livewire::actingAs($this->manager)->test(EditOrderPage::class, ['record' => $order->id]);

        $page->assertFormFieldHidden('delivery_city')->assertFormFieldHidden('delivery_branch_name')
            ->assertFormFieldHidden('delivery_branch_address')->assertFormFieldHidden('delivery_address');

        $page->fillForm(['delivery_method' => 'pickup'])
            ->assertFormFieldHidden('delivery_city')->assertFormFieldHidden('delivery_address');

        $page->fillForm(['delivery_method' => 'nova_poshta'])
            ->assertFormFieldVisible('delivery_city')->assertFormFieldVisible('delivery_branch_name')
            ->assertFormFieldVisible('delivery_branch_address')->assertFormFieldHidden('delivery_address');

        $page->fillForm(['delivery_method' => 'address'])
            ->assertFormFieldVisible('delivery_city')->assertFormFieldVisible('delivery_address')
            ->assertFormFieldHidden('delivery_branch_name')->assertFormFieldHidden('delivery_branch_address');
    }

    public function test_a_real_save_over_http_shows_on_the_card_and_the_journal(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);

        $html = $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk()->getContent();
        $body = $this->text($html);
        $this->assertStringContainsString('Доставка', $body);
        $this->assertStringContainsString('Одержувач платить перевізникові; у суму замовлення доставка не входить.', $body);

        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
        $snapshot = null;
        foreach ($m[1] as $raw) {
            $decoded = html_entity_decode($raw, ENT_QUOTES);
            if (str_ends_with(json_decode($decoded, true)['memo']['name'], 'EditOrder')) {
                $snapshot = $decoded;
            }
        }
        $this->assertNotNull($snapshot);

        $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), [
            'components' => [['snapshot' => $snapshot, 'updates' => [
                'data.delivery_method' => 'nova_poshta', 'data.delivery_city' => 'Харків',
                'data.delivery_branch_name' => 'Відділення 12', 'data.delivery_branch_address' => 'просп. Науки 7',
            ], 'calls' => [['path' => '', 'method' => 'save', 'params' => []]]]],
        ])->assertOk();

        $this->assertSame(DeliveryMethod::NovaPoshtaBranch, $order->fresh()->delivery_method);

        $card = $this->text($this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent());
        foreach (['Відділення Нової Пошти', 'Харків', 'Відділення 12', 'просп. Науки 7'] as $word) {
            $this->assertStringContainsString($word, $card);
        }
        $this->assertStringContainsString('доставка: не вказано → Відділення Нової Пошти, Харків, Відділення 12, просп. Науки 7', $card);
    }

    public function test_the_words_of_the_methods_are_the_ones_the_card_uses(): void
    {
        foreach (DeliveryMethod::cases() as $method) {
            $order = $this->ours();
            $this->deliver($order, new DeliveryCorrection($method, 'Київ', 'B', 'A', 'Z'));
            $card = $this->actingAs($this->manager)->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
            $this->assertStringContainsString($method->label(), $this->text($card));
        }
    }

    public function test_the_correction_sentence_stands_under_the_name_and_the_other_hints_stay(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);

        // The fields are hidden until "correct" is chosen, so the page is read after choosing it.
        $component = Livewire::test(EditOrderPage::class, ['record' => $order->id])->fillForm(['client_mode' => 'correct']);
        $body = $this->text($component->html());

        $this->assertStringContainsString('Виправлення змінить цю людину в усіх її замовленнях, зокрема в закритих. Якщо це інша людина, оберіть вище «Замінити іншим клієнтом».', $body);
        $this->assertStringContainsString(PhoneShape::HINT, $body, 'the phone keeps its own hint');

        $keep = $this->text(Livewire::test(EditOrderPage::class, ['record' => $order->id])->html());
        $this->assertStringNotContainsString('в усіх її замовленнях', $keep, 'not shown when the client is only kept');
    }

    public function test_an_imported_order_is_still_refused_delivery_and_nothing_is_written(): void
    {
        $client = Client::create(['name' => 'Імп', 'phone' => '+38 (050) 000-00-03', 'phone_key' => '500000003', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => 'request',
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => 9003, 'number' => 9003,
        ]);

        try {
            (new EditOrder)($this->manager, $order, [['product_id' => $this->product->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1]], delivery: $this->np());
            $this->fail('an imported order must stay read-only');
        } catch (ImportedOrderIsReadOnly) {
        }

        $this->assertNull($order->fresh()->delivery_method);
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->count());
    }
}
