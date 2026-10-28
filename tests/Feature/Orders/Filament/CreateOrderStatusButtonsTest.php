<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder as CreateOrderPage;
use App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderStatusLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-174-status-as-buttons.md: the starting status of a new order is
 * chosen by a button. Nothing about the buttons is written in code or template:
 * words, order, colour and icon are the rows of `order_status_labels` (P-91).
 * The tests move those rows and read what the real page draws.
 */
class CreateOrderStatusButtonsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function page(): string
    {
        return $this->get(OrderResource::getUrl('create'))->assertOk()->getContent();
    }

    /** @return list<string> the codes of the radio buttons, in the order they are drawn */
    private function codes(string $html): array
    {
        preg_match_all('/<input[^>]*type="radio"[^>]*value="([^"]+)"[^>]*fi-fo-toggle-buttons-input/', $html, $m);

        return $m[1];
    }

    /** @return list<string> the words on those buttons, in the same order */
    private function words(string $html): array
    {
        preg_match_all('/<label[^>]*for="form\.status-[^"]*"[^>]*>(.*?)<\/label>/su', $html, $m);

        return array_map(fn (string $l): string => preg_replace('/\s+/u', ' ', trim(strip_tags($l))), $m[1]);
    }

    private function label(OrderStatus $status): OrderStatusLabel
    {
        return OrderStatusLabel::where('code', $status->value)->sole();
    }

    public function test_the_page_draws_the_status_as_radio_buttons_not_a_list(): void
    {
        $html = $this->page();

        $this->assertCount(count(OrderStatus::cases()), $this->codes($html));
        $this->assertEqualsCanonicalizing(array_map(fn (OrderStatus $s) => $s->value, OrderStatus::cases()), $this->codes($html));
        $this->assertStringNotContainsString('type="checkbox"', substr($html, (int) strpos($html, 'fi-fo-toggle-buttons')), 'a checkbox could be unticked, leaving no status');
        $this->assertStringNotContainsString('data.status"', preg_replace('/<input[^>]*>/', '', $html), 'no select is left for the status');
        $this->assertStringContainsString('Статус на початку', $html);
    }

    public function test_the_buttons_follow_sort_order_not_id_nor_the_enum(): void
    {
        $default = $this->codes($this->page());

        // The owner reverses the order: the last one first.
        $codes = OrderStatusLabel::orderBy('sort_order')->pluck('code')->all();
        foreach (array_reverse($codes) as $i => $code) {
            OrderStatusLabel::where('code', $code)->sole()->update(['sort_order' => ($i + 1) * 10]);
        }

        $reversed = $this->codes($this->page());

        $this->assertSame(array_reverse($default), $reversed);
        $byId = OrderStatusLabel::orderBy('id')->pluck('code')->all();
        $this->assertNotSame($byId, $reversed, 'the fixture must tell sort_order from id');
        $this->assertNotSame(array_map(fn (OrderStatus $s) => $s->value, OrderStatus::cases()), $reversed);
    }

    public function test_the_words_come_from_the_settings_and_a_new_word_needs_no_code(): void
    {
        $this->label(OrderStatus::Verbal)->update(['name_uk' => 'Домовились телефоном, чекаємо на оплату']);
        $words = $this->words($this->page());

        $this->assertContains('Домовились телефоном, чекаємо на оплату', $words);
        $this->assertNotContains('Підтверджено по телефону', $words);
    }

    public function test_a_status_with_no_row_still_has_a_button_named_by_its_code_and_goes_last(): void
    {
        DB::table('order_status_labels')->where('code', OrderStatus::Paid->value)->delete();
        $this->label(OrderStatus::Processing)->update(['sort_order' => 999]);

        $codes = $this->codes($this->page());

        $this->assertCount(count(OrderStatus::cases()), $codes);
        $this->assertSame(OrderStatus::Paid->value, $codes[count($codes) - 1], 'a status with no row goes after every status that has one');
        $this->assertContains(OrderStatus::Paid->value, $this->words($this->page()));
    }

    public function test_colour_and_icon_come_from_the_settings_and_empty_means_gray(): void
    {
        $this->label(OrderStatus::Paid)->update(['color' => 'success', 'icon' => 'heroicon-o-banknotes']);
        $html = $this->page();

        preg_match('/<label[^>]*for="form\.status-paid"[^>]*>(.*?)<\/label>/su', $html, $paid);
        preg_match('/<label[^>]*for="form\.status-shipped"[^>]*>(.*?)<\/label>/su', $html, $shipped);
        $this->assertStringContainsString('fi-color-success', $paid[0]);
        $this->assertStringContainsString('<svg', $paid[1]);
        $this->assertStringNotContainsString('fi-color-success', $shipped[0]);
        $this->assertStringNotContainsString('<svg', $shipped[1]);
    }

    public function test_the_buttons_cost_no_extra_query(): void
    {
        $this->page();
        app(OrderStatusLabels::class)->forget();
        DB::enableQueryLog();
        $this->page();
        $reads = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'order_status_labels'))->count();
        DB::disableQueryLog();

        $this->assertSame(1, $reads, 'one read of the settings per request, however many buttons');
    }

    public function test_processing_is_chosen_when_the_form_opens(): void
    {
        Livewire::test(CreateOrderPage::class)->assertFormSet(['status' => OrderStatus::Processing->value]);
    }

    public function test_the_form_does_not_save_without_a_status(): void
    {
        Livewire::test(CreateOrderPage::class)
            ->fillForm(['status' => null])
            ->call('create')
            ->assertHasFormErrors(['status' => 'required']);

        $this->assertSame(0, Order::count());
    }

    public function test_the_chosen_status_survives_an_error_in_another_field(): void
    {
        Livewire::test(CreateOrderPage::class)
            ->fillForm(['status' => OrderStatus::Paid->value])
            ->call('create')
            ->assertHasFormErrors(['client_id'])
            ->assertFormSet(['status' => OrderStatus::Paid->value]);
    }

    public function test_the_edit_form_has_no_status_and_gets_none(): void
    {
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => Client::create(['name' => 'Тест', 'phone' => '+38 (050) 100-20-31', 'phone_key' => '501002031', 'source_site' => 'prokat'])->id, 'status' => OrderStatus::Request, 'channel' => 'phone', 'currency' => 'UAH',
            'total_amount' => '0', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);

        Livewire::test(EditOrder::class, ['record' => $order->getKey()])->assertFormFieldDoesNotExist('status');
    }
}
