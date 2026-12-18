<?php

namespace Tests\Feature\Customers;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Models\User;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientEvent;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * P-278 / ADR 0013: fixing a client's name or phone from the order form leaves a line in the journal
 * of the CLIENT: who, when, which field, from what to what, and from which order. All data is invented.
 * The word "клієнт" in the journal of the ORDER stays as it was.
 */
class ClientJournalTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create(['name' => 'Марія Менеджер']);
    }

    private function product(): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => 'Намет']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250, 4 => 1500, 5 => 1700] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $product;
    }

    private function client(string $name = 'Іван Тестовий', string $phone = '+38 (050) 000-00-01'): Client
    {
        return Client::create(['name' => $name, 'phone' => $phone, 'phone_key' => substr(preg_replace('/\D+/', '', $phone), -9), 'source_site' => 'prokat']);
    }

    private function orderOf(Client $client): Order
    {
        $lines = [['product_id' => $this->product()->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1]];

        return (new CreateOrder)($this->manager, $client->id, null, $lines)->order->fresh();
    }

    private function same(Order $order): array
    {
        return OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map(fn ($i) => [
            'item_id' => $i->id, 'product_id' => $i->catalogue_product_id,
            'date_from' => $i->rentalBooking->date_from->toDateString(), 'date_to' => $i->rentalBooking->date_to->toDateString(),
            'quantity' => (int) $i->quantity,
        ])->all();
    }

    private function edit(Order $order, ?int $replace = null, ?array $correct = null, ?User $actor = null, $amount = null, $reason = null): void
    {
        (new EditOrder)($actor ?? $this->manager, $order, $this->same($order), $replace, $correct, $amount, $reason);
    }

    public function test_a_phone_correction_writes_one_line_with_the_old_phone_the_new_one_and_the_order(): void
    {
        $client = $this->client();
        $order = $this->orderOf($client);

        $this->edit($order, correct: ['name' => 'Іван Тестовий', 'phone' => '+38 (067) 111-22-33']);

        $line = ClientEvent::with(['actor', 'order'])->sole();
        $this->assertSame([$client->id, $this->manager->id, $order->id, 'phone'], [$line->client_id, $line->actor_id, $line->order_id, $line->field]);
        $this->assertSame(['+38 (050) 000-00-01', '+38 (067) 111-22-33'], [$line->old_value, $line->new_value]);
        $this->assertNotNull($line->occurred_at);
        $this->assertSame('Телефон: «+38 (050) 000-00-01» → «+38 (067) 111-22-33»', $line->sentence());
        $this->assertSame('Марія Менеджер', $line->actorLabel());
        $this->assertSame('+38 (067) 111-22-33', $client->fresh()->phone, 'the correction itself still happens');
    }

    public function test_name_and_phone_together_are_two_lines_one_per_field_and_the_derived_key_is_not_one(): void
    {
        $client = $this->client();
        $order = $this->orderOf($client);

        $this->edit($order, correct: ['name' => '  Петро Новий ', 'phone' => '+38 (067) 111-22-33']);

        $this->assertSame(
            ['Імʼя: «Іван Тестовий» → «Петро Новий»', 'Телефон: «+38 (050) 000-00-01» → «+38 (067) 111-22-33»'],
            ClientEvent::orderBy('id')->get()->map->sentence()->all(),
        );
        $this->assertSame(['name', 'phone'], ClientEvent::orderBy('id')->pluck('field')->all(), 'phone_key is not a field a person types');
    }

    public function test_only_the_changed_field_is_written(): void
    {
        $client = $this->client();
        $order = $this->orderOf($client);

        $this->edit($order, correct: ['name' => 'Петро Новий', 'phone' => '+38 (050) 000-00-01']);

        $this->assertSame(['name'], ClientEvent::pluck('field')->all());
    }

    public function test_a_correction_that_changes_nothing_writes_nothing(): void
    {
        $client = $this->client();
        $order = $this->orderOf($client);

        $this->edit($order, correct: ['name' => ' Іван Тестовий ', 'phone' => '+38 (050) 000-00-01']);
        $this->edit($order);

        $this->assertSame(0, ClientEvent::count());
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Edit->value)->count());
    }

    public function test_the_word_client_stays_in_the_journal_of_the_order(): void
    {
        $this->assertSame('клієнт', EditOrder::CHANGE_WORDS['client']);
        $order = $this->orderOf($this->client());

        $this->edit($order, correct: ['name' => 'Петро Новий', 'phone' => '+38 (050) 000-00-01']);

        $this->assertSame('клієнт', OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Edit->value)->sole()->note);
        $this->assertSame(1, ClientEvent::count(), 'beside it, not instead of it');
    }

    public function test_replacing_the_client_writes_to_nobody_s_journal(): void
    {
        $old = $this->client();
        $other = $this->client('Інший Клієнт', '+38 (050) 000-00-02');
        $order = $this->orderOf($old);

        $this->edit($order, replace: $other->id);

        $this->assertSame($other->id, $order->fresh()->customer_id);
        $this->assertSame(0, ClientEvent::count(), 'neither the one replaced nor the one chosen');
        $this->assertSame('клієнт', OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Edit->value)->sole()->note);
    }

    public function test_a_client_from_legacy_is_refused_and_leaves_no_line(): void
    {
        $client = $this->client();
        $order = $this->orderOf($client);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => 'prokat', 'legacy_contact_id' => 555]);

        try {
            $this->edit($order, correct: ['name' => 'Петро Новий', 'phone' => '+38 (067) 111-22-33']);
            $this->fail('refused');
        } catch (OrderEditRefused) {
        }

        $this->assertSame(0, ClientEvent::count());
    }

    public function test_a_save_that_is_undone_leaves_no_line(): void
    {
        $client = $this->client();
        $order = $this->orderOf($client);

        try {
            $this->edit($order, correct: ['name' => 'Петро Новий', 'phone' => '+38 (067) 111-22-33'], amount: '999999', reason: 'manager');
            $this->fail('a discount above the sum is refused');
        } catch (OrderEditRefused) {
        }

        $this->assertSame('Іван Тестовий', $client->fresh()->name);
        $this->assertSame(0, ClientEvent::count(), 'the line goes with the transaction');
    }

    public function test_a_line_is_neither_edited_nor_deleted(): void
    {
        $order = $this->orderOf($this->client());
        $this->edit($order, correct: ['name' => 'Петро Новий', 'phone' => '+38 (050) 000-00-01']);
        $line = ClientEvent::sole();

        try {
            $line->update(['new_value' => 'інше']);
            $this->fail('edited');
        } catch (LogicException) {
        }
        try {
            $line->delete();
            $this->fail('deleted');
        } catch (LogicException) {
        }
        $this->assertSame('Петро Новий', ClientEvent::sole()->new_value);
    }

    public function test_the_card_shows_the_line_in_words_with_the_order_and_the_time_of_the_shop(): void
    {
        $client = $this->client();
        $order = $this->orderOf($client);
        $this->edit($order, correct: ['name' => 'Іван Тестовий', 'phone' => '+38 (067) 111-22-33']);
        ClientEvent::query()->update(['occurred_at' => '2026-01-15 10:00:00']);

        $html = $this->actingAs($this->manager)->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()->getContent();
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));

        $this->assertStringContainsString('Виправлення даних', $text);
        $this->assertStringContainsString('15.01.2026 12:00 Марія Менеджер Телефон: «+38 (050) 000-00-01» → «+38 (067) 111-22-33» 100000 (провізорний)', $text);
        $this->assertStringContainsString(OrderResource::getUrl('view', ['record' => $order]), $html, 'the order is a link to its card');
    }

    public function test_the_card_of_a_client_never_corrected_says_there_is_nothing(): void
    {
        $client = $this->client();

        $html = $this->actingAs($this->manager)->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()->getContent();

        $this->assertStringContainsString('data-client-journal-empty', $html);
    }

    public function test_the_journal_is_closed_to_whoever_the_card_is_closed_to(): void
    {
        $client = $this->client();
        $order = $this->orderOf($client);
        $this->edit($order, correct: ['name' => 'Петро Новий', 'phone' => '+38 (050) 000-00-01']);

        $ordersOnly = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Лише замовлення', [Power::Orders])->code]);
        $this->actingAs($ordersOnly)->get(ClientResource::getUrl('view', ['record' => $client]))->assertForbidden();

        $withClients = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Клієнти', [Power::Clients])->code]);
        $html = $this->actingAs($withClients)->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()->getContent();
        $this->assertStringContainsString('data-client-journal', $html);
    }

    public function test_a_line_without_a_person_says_it_came_from_the_shell_and_a_deleted_order_is_said(): void
    {
        $client = $this->client();
        $order = $this->orderOf($client);
        $line = ClientEvent::create(['client_id' => $client->id, 'actor_id' => null, 'order_id' => $order->id, 'field' => 'name', 'old_value' => null, 'new_value' => 'Нове', 'occurred_at' => now()]);

        $this->assertSame('з оболонки сервера', $line->actorLabel());
        $this->assertSame('Імʼя: порожньо → «Нове»', $line->sentence());
    }

    /**
     * P-683: the words of a line (the field, "empty", the shell) follow the panel's language; what is stored
     * stays the code of the field and the typed values, so the same row reads in uk, en and de.
     */
    public function test_a_line_is_worded_in_the_language_of_the_panel_and_stored_without_words(): void
    {
        $line = ClientEvent::create(['client_id' => $this->client()->id, 'actor_id' => null, 'field' => 'name', 'old_value' => null, 'new_value' => 'Нове', 'occurred_at' => now()]);

        $this->assertSame('Імʼя: порожньо → «Нове»', $line->sentence());
        app()->setLocale('en');
        $this->assertSame('Name: empty → «Нове»', $line->sentence());
        $this->assertSame('from the server shell', $line->actorLabel());
        app()->setLocale('de');
        $this->assertSame('Name: leer → «Нове»', $line->sentence());
        $this->assertSame('Telefon', ClientEvent::fieldLabel('phone'));

        $this->assertSame(['name', null, 'Нове'], [$line->fresh()->field, $line->fresh()->old_value, $line->fresh()->new_value]);
    }
}
