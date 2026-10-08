<?php

namespace Tests\Feature\Orders\Filament;

use App\Enums\OrderCardWidth;
use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-158-order-card-blocks.md: the order of the blocks of the card, and the
 * width switch remembered per user in `users.order_card_width`.
 *
 * Border of the proof: these tests read the markup and the stored value. That the
 * narrow card looks right on a wide monitor, and the button is reachable, is seen
 * in a browser.
 */
class OrderCardBlocksTest extends TestCase
{
    use RefreshDatabase;

    private function order(): Order
    {
        $client = Client::create(['name' => 'Блок Клієнт', 'phone' => '+38 (050) 100-20-31', 'phone_key' => '501002031', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '4000', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => null,
        ]);
    }

    private function page(User $user, Order $order): string
    {
        return $this->actingAs($user)->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    /** @return list<string> */
    private function titles(string $html): array
    {
        preg_match_all('/<h\d[^>]*fi-section-header-heading[^>]*>(.*?)<\/h\d>/s', $html, $m);

        return array_map(fn ($t) => trim(strip_tags($t)), $m[1]);
    }

    public function test_the_blocks_stand_in_the_order_the_owner_reads_them(): void
    {
        $html = $this->page(User::factory()->fullAccess()->create(), $this->order());

        $this->assertSame(['Замовлення', 'Клієнт', 'Позиції', 'Застава', 'Доставка', 'Події'], $this->titles($html));
    }

    public function test_an_empty_delivery_stays_on_the_card_and_says_so(): void
    {
        $html = $this->page(User::factory()->fullAccess()->create(), $this->order());

        $this->assertContains('Доставка', $this->titles($html));
        $this->assertStringContainsString('fi-orders-delivery-unknown', $html);
    }

    public function test_the_content_of_the_blocks_is_still_there(): void
    {
        $html = preg_replace('/\s+/u', ' ', strip_tags($this->page(User::factory()->fullAccess()->create(), $this->order())));

        foreach (['Блок Клієнт', 'Вартість доставки', 'Знижка', 'Коментар', 'Перевести в стан'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_the_edit_button_is_still_the_first_thing_of_the_order_block(): void
    {
        $order = $this->order();
        $html = $this->page(User::factory()->fullAccess()->create(), $order);

        $this->assertSame(1, substr_count($html, 'data-order-edit'));
        $this->assertLessThan(strpos($html, 'fi-orders-facts'), strpos($html, 'data-order-edit'));
        $this->assertLessThan(strpos($html, 'fi-orders-transition__title'), strpos($html, 'data-order-edit'));
    }

    public function test_a_new_user_reads_the_narrow_card(): void
    {
        $user = User::factory()->fullAccess()->create();

        $html = $this->page($user, $this->order());

        $this->assertStringContainsString('fi-width-'.OrderCardWidth::Narrow->contentWidth()->value, $html);
        $this->assertStringNotContainsString('fi-width-full', $html);
        $this->assertStringContainsString('На всю ширину', $html);
    }

    public function test_the_switch_changes_the_width_and_the_choice_is_remembered(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();
        $this->actingAs($user);

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->callAction('cardWidth');

        $this->assertSame('full', $user->fresh()->getRawOriginal('order_card_width'));
        $html = $this->page($user->fresh(), $order);
        $this->assertStringContainsString('fi-width-full', $html);
        $this->assertStringContainsString('Вузько', $html);

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->callAction('cardWidth');

        $this->assertSame('narrow', $user->fresh()->getRawOriginal('order_card_width'));
        $this->assertStringNotContainsString('fi-width-full', $this->page($user->fresh(), $order));
    }

    public function test_the_width_belongs_to_one_user(): void
    {
        $order = $this->order();
        $mine = User::factory()->fullAccess()->create();
        $other = User::factory()->fullAccess()->create();

        $this->actingAs($mine);
        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->callAction('cardWidth');

        $this->assertStringContainsString('fi-width-full', $this->page($mine->fresh(), $order));
        $this->assertStringNotContainsString('fi-width-full', $this->page($other->fresh(), $order));
        $this->assertSame('narrow', $other->fresh()->getRawOriginal('order_card_width'));
    }

    public function test_the_value_is_a_named_column_and_not_a_bag(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'order_card_width'));
        foreach (['preferences', 'settings', 'ui_settings', 'options', 'meta'] as $bag) {
            $this->assertFalse(Schema::hasColumn('users', $bag), $bag);
        }
        $this->assertNotContains('order_card_width', (new User)->getFillable(), 'only the card\'s own switch writes it');
    }

    public function test_the_narrow_width_is_filaments_own_class_and_the_wide_one_is_the_panels(): void
    {
        $css = file_get_contents(public_path('css/filament/filament/app.css'));

        foreach ([OrderCardWidth::Narrow, OrderCardWidth::Full] as $width) {
            $this->assertStringContainsString('.fi-width-'.$width->contentWidth()->value, $css, 'the class exists in the panel stylesheet');
        }
    }
}
