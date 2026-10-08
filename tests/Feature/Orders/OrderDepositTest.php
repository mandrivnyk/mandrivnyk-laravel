<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\CustomDeposit;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Filament\OrderDepositPresenter;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder as CreateOrderPage;
use App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder as EditOrderPage;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\MakesDepositFixtures;
use Tests\TestCase;

/**
 * docs/tasks/P-149-deposit-rules.md: the deposit of an order. The order carries
 * its own numbers; the settings are read once, when the order is made.
 */
class OrderDepositTest extends TestCase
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

    private function client(): Client
    {
        return Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);
    }

    private function line($product, int $qty = 1): array
    {
        return ['product_id' => $product->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => $qty];
    }

    private function threeLines(?CustomDeposit $custom = null): Order
    {
        static $n = 0;
        $n++;
        $a = $this->depositProduct("a{$n}", ['used' => 3800, 'new' => 5420]);
        $b = $this->depositProduct("b{$n}", ['used' => 1000]);
        $c = $this->depositProduct("c{$n}", ['new' => 500]); // no used variant: the new one is taken

        return (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($a), $this->line($b, 2), $this->line($c)], customDeposit: $custom)->order->fresh();
    }

    private function card(Order $order): array
    {
        return OrderDepositPresenter::card(OrderResource::loadCard(Order::find($order->id)));
    }

    public function test_the_deposit_of_an_order_is_the_sum_over_its_lines_and_half_with_a_document(): void
    {
        $order = $this->threeLines();

        $this->assertSame(
            ['3800.00', '2000.00', '500.00'],
            RentalBooking::where('order_id', $order->id)->orderBy('id')->pluck('deposit_amount')->all(),
            'line deposit = unit deposit x quantity (legacy: deposit_price x quantity)'
        );
        $card = $this->card($order);
        $this->assertSame('6 300 грн', $card['full']);
        $this->assertSame('3 150 грн', $card['with_document']);
        $this->assertSame(50, $card['percent']);
        $this->assertSame(['Водійські права', 'Закордонний паспорт (біометричний)'], $card['documents']);
        $this->assertSame(['Готівка', 'Переказ на рахунок'], $card['forms']);
    }

    public function test_changing_the_settings_does_not_move_an_order_that_exists(): void
    {
        $order = $this->threeLines();
        $before = $this->card($order);

        $row = RentalShopSetting::current();
        $row->update(['deposit_document_percent' => 30, 'deposit_documents' => ['Паспорт'], 'deposit_forms' => ['Готівка']]);

        $this->assertSame($before, $this->card($order), 'the card reads the order, not the settings');
        // saving the order with nothing changed rewrites nothing either
        $same = OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map(fn ($i) => [
            'item_id' => $i->id, 'product_id' => $i->catalogue_product_id, 'quantity' => (int) $i->quantity,
            'date_from' => $i->rentalBooking->date_from->toDateString(), 'date_to' => $i->rentalBooking->date_to->toDateString(),
        ])->all();
        $edited = (new EditOrder)($this->manager, $order, $same);
        $this->assertFalse($edited->changed());
        $this->assertSame($before, $this->card($order));

        // and a NEW order does take the new rule
        $new = (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($this->depositProduct('z', ['used' => 100, 'new' => 900]))])->order->fresh();
        $card = $this->card($new);
        $this->assertSame('100 грн', $card['full'], 'the base is the used variant (P-152), not a setting');
        $this->assertSame('30 грн', $card['with_document']);
        $this->assertSame(['Паспорт'], $card['documents']);
    }

    public function test_an_individual_deposit_keeps_the_figure_and_the_text_and_is_visible_as_such(): void
    {
        $plain = $this->threeLines();
        $custom = $this->threeLines(new CustomDeposit('2000', 'Тільки паспорт і 2000 грн, домовились по телефону'));

        $fresh = $custom->fresh();
        $this->assertSame('2000.00', $fresh->deposit_custom_amount);
        $this->assertSame('Тільки паспорт і 2000 грн, домовились по телефону', $fresh->deposit_custom_note);
        $this->assertNull($plain->fresh()->deposit_custom_note);

        $card = $this->card($custom);
        $this->assertSame('2 000 грн', $card['custom']['amount']);
        $this->assertSame('6 300 грн', $card['full'], 'what the rule would give stays beside it');
        $this->assertNull($this->card($plain)['custom']);
        $this->assertNotNull(\App\Modules\Orders\Filament\OrderDepositPresenter::listMark($custom->fresh()));
        $this->assertNull(\App\Modules\Orders\Filament\OrderDepositPresenter::listMark($plain->fresh()));
    }

    public function test_an_individual_deposit_needs_both_a_figure_and_a_text_and_zero_is_a_figure(): void
    {
        foreach ([['abc', 'x'], ['', 'x'], ['-5', 'x'], ['100', ''], ['100', '   ']] as [$amount, $note]) {
            try {
                new CustomDeposit($amount, $note);
                $this->fail("refused: [$amount] [$note]");
            } catch (OrderEditRefused) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('0.00', (new CustomDeposit('0', 'застава не береться'))->amount);
    }

    public function test_editing_sets_changes_and_clears_the_individual_deposit_and_the_journal_says_so(): void
    {
        $order = $this->threeLines();
        $lines = OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map(fn ($i) => [
            'item_id' => $i->id, 'product_id' => $i->catalogue_product_id, 'quantity' => (int) $i->quantity,
            'date_from' => '2030-02-05', 'date_to' => '2030-02-08',
        ])->all();

        $r = (new EditOrder)($this->manager, $order, $lines, customDeposit: new CustomDeposit('1500', 'права'));
        $this->assertSame(['deposit'], $r->changes);
        $this->assertSame('права', $order->fresh()->deposit_custom_note);
        $this->assertStringContainsString('застава', OrderEvent::where('order_id', $order->id)->latest('id')->value('note'));

        $same = (new EditOrder)($this->manager, $order->fresh(), $lines, customDeposit: new CustomDeposit('1500', 'права'));
        $this->assertFalse($same->changed(), 'the same figure and text is no change');

        (new EditOrder)($this->manager, $order->fresh(), $lines, customDeposit: null);
        $this->assertNull($order->fresh()->deposit_custom_note);
        $this->assertNull($order->fresh()->deposit_custom_amount);
    }

    public function test_a_product_without_a_used_variant_does_not_break_and_the_line_says_what_is_taken(): void
    {
        $product = $this->depositProduct('no-used', ['new' => 5420]);
        $line = OrderFormPresenter::line($product->id, '2030-02-05', '2030-02-08', 1);

        $this->assertSame('5 420 грн', $line['deposit']);
        $this->assertStringContainsString('Б/в-варіанта з ціною немає', $line['deposit_note']);
        $this->assertStringContainsString('нового варіанта', $line['deposit_note']);

        $plain = OrderFormPresenter::line($this->depositProduct('with-used', ['used' => 3800])->id, '2030-02-05', '2030-02-08', 1);
        $this->assertNull($plain['deposit_note'], 'the plain rule needs no explanation');
    }

    public function test_a_product_with_nothing_priced_has_an_unknown_deposit_not_zero(): void
    {
        $order = (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($this->depositProduct('bare'))])->order->fresh();

        $this->assertNull(RentalBooking::where('order_id', $order->id)->value('deposit_amount'));
        $card = $this->card($order);
        $this->assertNull($card['full']);
        $this->assertSame(1, $card['unknown_lines']);
        $line = OrderFormPresenter::line($this->depositProduct('bare2')->id, '2030-02-05', '2030-02-08', 1);
        $this->assertNull($line['deposit']);
        $this->assertStringContainsString('Сума лишиться невідомою', $line['deposit_note']);
    }

    public function test_the_card_over_http_shows_full_with_document_and_the_documents(): void
    {
        $order = $this->threeLines();

        $html = $this->actingAs($this->manager)->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-deposit-full>\s*6 300 грн/u', $html);
        $this->assertMatchesRegularExpression('/data-deposit-with-document>\s*3 150 грн/u', $html);
        $this->assertStringContainsString('Водійські права, Закордонний паспорт (біометричний)', $html);
        $this->assertStringContainsString('Готівка, Переказ на рахунок', $html);
        $this->assertStringNotContainsString('data-order-deposit="custom"', $html);
    }

    public function test_an_order_with_an_individual_deposit_looks_different_on_the_card_and_in_the_list(): void
    {
        $order = $this->threeLines(new CustomDeposit('2000', 'Лише паспорт'));
        $user = $this->actingAs($this->manager);

        $html = $user->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $this->assertStringContainsString('data-order-deposit="custom"', $html);
        $this->assertStringContainsString('Лише паспорт', $html);
        $this->assertStringContainsString('За правилом було б', $html);

        $list = $user->get(OrderResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringContainsString('індивід. застава', $list);
    }

    public function test_an_order_with_no_recorded_terms_is_not_given_today_s_rule(): void
    {
        $order = $this->threeLines();
        Order::where('id', $order->id)->update(['deposit_document_percent' => null, 'deposit_documents' => null, 'deposit_forms' => null]);

        $html = $this->actingAs($this->manager)->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();

        $this->assertStringContainsString('data-deposit-terms-missing', $html);
        $this->assertStringNotContainsString('data-deposit-with-document', $html);
        $this->assertStringNotContainsString('Водійські права', $html);
    }

    public function test_the_create_form_keeps_what_the_manager_typed(): void
    {
        $product = $this->depositProduct('f', ['used' => 3800]);
        $this->actingAs($this->manager);

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_mode' => 'new', 'new_client_name' => 'Олена', 'new_client_phone' => '+38 (050) 777-88-99',
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'deposit_custom' => true, 'deposit_custom_amount' => 1200, 'deposit_custom_note' => 'Права замість грошей',
            ])->call('create')->assertHasNoFormErrors();

        $order = Order::latest('id')->first();
        $this->assertSame('1200.00', $order->deposit_custom_amount);
        $this->assertSame('Права замість грошей', $order->deposit_custom_note);
    }

    public function test_the_create_form_refuses_an_individual_deposit_without_a_text(): void
    {
        $product = $this->depositProduct('g', ['used' => 3800]);
        $this->actingAs($this->manager);

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_mode' => 'new', 'new_client_name' => 'Олена', 'new_client_phone' => '+38 (050) 777-88-99',
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'deposit_custom' => true, 'deposit_custom_amount' => 1200, 'deposit_custom_note' => '',
            ])->call('create')->assertHasFormErrors(['deposit_custom_note' => 'required']);

        $this->assertSame(0, Order::count());
    }

    public function test_the_edit_form_shows_and_saves_the_individual_deposit(): void
    {
        $order = $this->threeLines(new CustomDeposit('700', 'стара домовленість'));
        $this->actingAs($this->manager);

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->assertFormSet(['deposit_custom' => true, 'deposit_custom_amount' => 700.0, 'deposit_custom_note' => 'стара домовленість'])
            ->fillForm(['deposit_custom' => false])
            ->call('save')->assertHasNoFormErrors();

        $this->assertNull($order->fresh()->deposit_custom_note);
    }
}
