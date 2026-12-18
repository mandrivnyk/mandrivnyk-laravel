<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Enums\DiscountReason;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder as EditOrderPage;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Pricing\PriceCalculator;
use App\Modules\Rental\Pricing\Tariff;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * docs/tasks/P-132-edit-order.md, the screen: access and the "why read-only"
 * words over real HTTP, one real Livewire save, the form's own refusals, and
 * the absence of any price input.
 */
class EditOrderScreenTest extends TestCase
{
    use AssertsNotificationBody;
    use RefreshDatabase;

    private const TIERS = [1 => 500.40, 2 => 900.60, 3 => 1250.60, 4 => 1500, 5 => 1700];

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
    }

    private function product(string $slug = 'tent'): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => "Намет {$slug}"]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach (self::TIERS as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $product;
    }

    private function calc(int $days, int $qty = 1): float
    {
        return (new PriceCalculator)->total(new Tariff(self::TIERS, tierCount: 5, priceNext: 150), $days, $qty);
    }

    private function ours(?CatalogueProduct $product = null): Order
    {
        $product ??= $this->product();
        $client = Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);

        return (new CreateOrder)($this->manager, $client->id, null, [['product_id' => $product->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1]])->order->fresh();
    }

    private function imported(): Order
    {
        $client = Client::create(['name' => 'Перенесений', 'phone' => '+38 (050) 100-20-30', 'phone_key' => '501002030', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Returned, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => 9001, 'number' => 9001,
        ]);
    }

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', trim(strip_tags(html_entity_decode($html, ENT_QUOTES))));
    }

    private function snapshotOf(string $html): string
    {
        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
        foreach ($m[1] as $raw) {
            $snapshot = html_entity_decode($raw, ENT_QUOTES);
            if (str_ends_with(json_decode($snapshot, true)['memo']['name'], 'EditOrder')) {
                return $snapshot;
            }
        }
        $this->fail('no Livewire snapshot of EditOrder on the page');
    }

    public function test_our_order_opens_for_editing_over_http_and_the_card_links_to_it(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);

        $edit = $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk()->getContent();
        $this->assertStringContainsString('Редагування замовлення', $edit);
        $this->assertStringContainsString('Намет tent', $edit);

        foreach ([OrderResource::getUrl('view', ['record' => $order]), OrderResource::getUrl('index').'?order='.$order->id] as $url) {
            $card = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('data-order-edit', $card);
            $this->assertStringContainsString(OrderResource::getUrl('edit', ['record' => $order]), $card);
            $this->assertStringNotContainsString('fi-orders-edit-refusal', $card);
        }
    }

    public function test_an_imported_order_says_why_until_when_and_where_to_fix_it_now_over_http(): void
    {
        $order = $this->imported();
        $this->actingAs($this->manager);

        foreach ([OrderResource::getUrl('view', ['record' => $order]), OrderResource::getUrl('index').'?order='.$order->id] as $url) {
            $card = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('data-order-edit', $card);
            $this->assertStringContainsString('fi-orders-edit-refusal', $card);
            $text = $this->text($card);
            $this->assertStringContainsString('наступний імпорт', $text, 'the reason');
            $this->assertStringContainsString('до перемикання', $text, 'the horizon');
            $this->assertStringContainsString('у старій адмінці (Webasyst) прокату', $text, 'where to fix it now');
        }

        // a bookmark of the edit page does not open a form: it goes back to the card
        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertRedirect(OrderResource::getUrl('view', ['record' => $order]));
        // Filament 5.12 (03.12): the session no longer holds the notifications, only a pointer to the mailbox
        // that does (`{"mailbox":"<hash>"}`), so the words are read from the mailbox itself. Same claim, new
        // place; `flush()` moves what this request pushed from pending to readable.
        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();
        $this->assertStringContainsString('перепише будь-яку правку', json_encode($mailbox->pull(), JSON_UNESCAPED_UNICODE), 'the redirect tells the person why the form did not open');
    }

    public function test_the_role_decides_in_both_directions(): void
    {
        $order = $this->ours();

        $this->actingAs(User::factory()->staff()->create());
        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertForbidden();
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertForbidden();

        $this->actingAs($this->manager);
        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk();

        // an imported order does not leak to a role without access either: 403, not the redirect
        $this->actingAs(User::factory()->staff()->create());
        $this->get(OrderResource::getUrl('edit', ['record' => $this->imported()]))->assertForbidden();
    }

    public function test_there_is_no_price_input_on_the_screen(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);

        $html = $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk()->getContent();
        preg_match_all('/wire:model[\.a-z]*="(data\.[^"]+)"/', $html, $m);
        $names = array_unique($m[1]);

        $this->assertNotEmpty($names);
        foreach ($names as $name) {
            $this->assertDoesNotMatchRegularExpression('/price|total|cost|sum/i', $name, "an input that could take a price: {$name}");
        }
        $this->assertContains('data.discount_amount', $names, 'the discount is the one money input and it is a discount');
        $this->assertStringNotContainsString('name="unit_price"', $html);
        $this->assertStringNotContainsString('name="total_amount"', $html);
    }

    public function test_one_real_livewire_save_over_http_stores_the_discount_and_leaves_the_event(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);
        $snapshot = $this->snapshotOf($this->get(OrderResource::getUrl('edit', ['record' => $order]))->getContent());

        $post = fn (array $updates) => $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), [
            'components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => [['path' => '', 'method' => 'save', 'params' => []]]]],
        ])->assertOk();

        // amount without a reason: the form does not let it through
        $post(['data.discount_amount' => '50', 'data.discount_reason' => null]);
        $this->assertSame('0.0000', $order->fresh()->discount_amount);
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Edit->value)->count());

        $post(['data.discount_amount' => '50', 'data.discount_reason' => 'student']);

        $fresh = $order->fresh();
        $this->assertSame('50.0000', $fresh->discount_amount);
        $this->assertSame(DiscountReason::Student, $fresh->discount_reason);
        $event = OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Edit->value)->sole();
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertEqualsWithDelta(now()->timestamp, $event->occurred_at->timestamp, 5);
    }

    public function test_the_form_refuses_a_discount_without_a_reason(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->fillForm(['discount_amount' => 100, 'discount_reason' => null])
            ->call('save')
            ->assertHasFormErrors(['discount_reason' => 'required']);
        $this->assertSame('0.0000', $order->fresh()->discount_amount);

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->fillForm(['discount_amount' => 100, 'discount_reason' => 'military'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(DiscountReason::Military, $order->fresh()->discount_reason);
    }

    public function test_new_dates_through_the_form_are_priced_by_the_calculator(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);
        $item = OrderItem::where('order_id', $order->id)->sole();
        $page = Livewire::test(EditOrderPage::class, ['record' => $order->id]);
        $key = array_key_first($page->get('data.items'));

        $page->fillForm(['shared_from' => '2030-02-05', 'shared_to' => '2030-02-13', 'items' => [$key => ['item_id' => $item->id, 'product_id' => $item->catalogue_product_id, 'quantity' => 2]]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEqualsWithDelta($this->calc(8, 2), (float) $order->fresh()->total_amount, 0.00001);
        $this->assertEqualsWithDelta($this->calc(8, 2), (float) RentalBooking::where('order_id', $order->id)->sole()->total_price, 0.00001);
    }

    public function test_the_last_line_cannot_be_removed_on_the_form_and_an_empty_list_does_not_save(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);
        $page = Livewire::test(EditOrderPage::class, ['record' => $order->id]);
        $key = array_key_first($page->get('data.items'));

        $page->assertFormComponentActionHidden('items', 'delete', arguments: ['item' => $key]);
        $page->fillForm(['items' => []])->call('save')->assertHasFormErrors(['items']);
        $this->assertSame(1, OrderItem::where('order_id', $order->id)->count());
    }

    public function test_a_second_line_can_be_removed_on_the_form(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);
        $b = $this->product('b');
        $page = Livewire::test(EditOrderPage::class, ['record' => $order->id]);
        $items = $page->get('data.items');
        $key = array_key_first($items);
        $items['new'] = ['item_id' => null, 'product_id' => $b->id, 'date_from' => '2030-05-01', 'date_to' => '2030-05-02', 'quantity' => 1];
        $page->fillForm(['individual_dates' => true, 'items' => $items])->call('save')->assertHasNoFormErrors();
        $this->assertSame(2, OrderItem::where('order_id', $order->id)->count());

        $page = Livewire::test(EditOrderPage::class, ['record' => $order->id]);
        $keys = array_keys($page->get('data.items'));
        $page->assertFormComponentActionVisible('items', 'delete', arguments: ['item' => $keys[0]])
            ->callFormComponentAction('items', 'delete', arguments: ['item' => $keys[0]])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(1, OrderItem::where('order_id', $order->id)->count());
        $this->assertNotNull($key);
    }

    public function test_the_client_is_replaced_or_corrected_through_the_form(): void
    {
        $order = $this->ours();
        $other = Client::create(['name' => 'Олена', 'phone' => '+38 (050) 777-88-99', 'phone_key' => '507778899', 'source_site' => 'prokat']);
        $this->actingAs($this->manager);

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->fillForm(['client_mode' => 'correct', 'client_name' => 'Іван Петренко', 'client_phone' => '+38 (067) 000-11-22'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('Іван Петренко', Client::find($order->customer_id)->name);

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->fillForm(['client_mode' => 'replace', 'client_id' => $other->id])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame($other->id, $order->fresh()->customer_id);
        $this->assertSame(2, Client::count());
    }

    public function test_the_form_does_not_offer_to_correct_a_client_that_came_from_legacy(): void
    {
        $order = $this->ours();
        ClientLegacyLink::create(['client_id' => $order->customer_id, 'source' => 'prokat', 'legacy_contact_id' => 71]);
        $this->actingAs($this->manager);

        $html = $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk()->getContent();

        $this->assertStringNotContainsString('Виправити імʼя й телефон поточного', $html);
        $this->assertStringContainsString('Замінити іншим клієнтом', $html);
        $this->assertStringContainsString('старій адмінці', $this->text($html));
    }

    public function test_a_conflict_is_shown_in_a_notification_and_the_save_still_happens(): void
    {
        $product = $this->product();
        $first = $this->ours($product);
        $mine = (new CreateOrder)($this->manager, $first->customer_id, null, [['product_id' => $product->id, 'date_from' => '2030-06-01', 'date_to' => '2030-06-03', 'quantity' => 1]])->order;
        $item = OrderItem::where('order_id', $mine->id)->sole();
        $this->actingAs($this->manager);

        $page = Livewire::test(EditOrderPage::class, ['record' => $mine->id]);
        $key = array_key_first($page->get('data.items'));
        $page->fillForm(['shared_from' => '2030-02-06', 'shared_to' => '2030-02-09', 'items' => [$key => ['item_id' => $item->id, 'product_id' => $product->id, 'quantity' => 1]]])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame('2030-02-06', RentalBooking::where('order_id', $mine->id)->sole()->date_from->toDateString());
    }

    public function test_the_edit_page_offers_no_deletion(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);

        $this->assertFalse(OrderResource::canDelete($order));
        $this->assertFalse(OrderResource::canDeleteAny());
        Livewire::test(EditOrderPage::class, ['record' => $order->id])->assertActionDoesNotExist('delete');
        $this->assertStringNotContainsString('Видалити', $this->get(OrderResource::getUrl('edit', ['record' => $order]))->getContent());
    }

    /** P-211: a refusal of the action reaches the person with the action's own words. */
    public function test_the_save_refused_for_a_discount_above_the_sum_tells_the_person_what_to_do(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->fillForm(['discount_amount' => 99999, 'discount_reason' => 'student'])
            ->call('save');

        $this->assertNotificationBody('Замовлення не збережено', 'Знижка 99999 грн більша за суму позицій', 'замовлення не може коштувати менше за нуль', 'зменште її');
        $this->assertSame('0.0000', $order->fresh()->discount_amount);
    }

    /** P-211: the saved order with a clash says the clash is left to the manager. */
    public function test_the_saved_order_with_a_clash_says_it_is_saved_and_the_decision_is_theirs(): void
    {
        $product = $this->product();
        $first = $this->ours($product);
        $mine = (new CreateOrder)($this->manager, $first->customer_id, null, [['product_id' => $product->id, 'date_from' => '2030-06-01', 'date_to' => '2030-06-03', 'quantity' => 1]])->order;
        $item = OrderItem::where('order_id', $mine->id)->sole();
        $this->actingAs($this->manager);

        $page = Livewire::test(EditOrderPage::class, ['record' => $mine->id]);
        $key = array_key_first($page->get('data.items'));
        $page->fillForm(['shared_from' => '2030-02-06', 'shared_to' => '2030-02-09', 'items' => [$key => ['item_id' => $item->id, 'product_id' => $product->id, 'quantity' => 1]]])
            ->call('save');

        $this->assertNotificationBody('Замовлення '.$mine->number.' (провізорний) збережено', 'Є накладки з іншими бронюваннями', 'Замовлення збережено; рішення за вами.');
    }

    /** P-211: the notice of a saved order names the new total. */
    public function test_the_notice_of_a_saved_order_names_its_new_total(): void
    {
        $order = $this->ours();
        $this->actingAs($this->manager);

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->fillForm(['discount_amount' => 50, 'discount_reason' => 'student'])
            ->call('save');

        $this->assertNotificationBody('Замовлення '.$order->number.' (провізорний) збережено', 'Сума: '.OrderCardPresenter::money($order->fresh()->total_amount));
    }

    /** P-243: the title of the saved notice names the order by the number the screen writes everywhere. */
    public function test_the_saved_notice_is_titled_with_the_number_of_the_order(): void
    {
        $order = $this->ours();
        $this->assertNotNull($order->number);
        $this->actingAs($this->manager);

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->fillForm(['discount_amount' => 50, 'discount_reason' => 'student'])
            ->call('save');

        $this->assertNotificationBody('Замовлення '.$order->number.' (провізорний) збережено', 'Сума: ');
    }

    /** P-243: no number, the old title; the internal id is never put in its place. */
    public function test_the_saved_notice_of_an_order_without_a_number_keeps_the_plain_title(): void
    {
        $order = $this->ours();
        $order->forceFill(['number' => null])->save();
        $this->actingAs($this->manager);

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->fillForm(['discount_amount' => 50, 'discount_reason' => 'student'])
            ->call('save');

        $this->assertNotificationBody('Замовлення збережено', 'Сума: ');
    }
}
