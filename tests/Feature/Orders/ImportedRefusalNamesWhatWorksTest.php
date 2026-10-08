<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P-139: the refusals of an imported order say what DOES work here (an order
 * created in this admin is edited and changes status), and keep the three
 * parts P-79 asked for: why, until when, where to fix it now.
 */
class ImportedRefusalNamesWhatWorksTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function refusals(): array
    {
        return ['status' => ['make'], 'edit' => ['forEdit']];
    }

    private function message(string $factory): string
    {
        return ImportedOrderIsReadOnly::$factory()->getMessage();
    }

    #[DataProvider('refusals')]
    public function test_it_names_that_an_order_created_here_works(string $factory): void
    {
        $this->assertStringContainsString('замовлення, створене в цій адмінці,', $this->message($factory));
    }

    public function test_the_edit_refusal_names_editing_and_the_status_one_names_status(): void
    {
        $this->assertStringContainsString('створене в цій адмінці, редагується тут', $this->message('forEdit'));
        $this->assertStringContainsString('створене в цій адмінці, змінює статус тут', $this->message('make'));
    }

    #[DataProvider('refusals')]
    public function test_the_reason_is_kept(string $factory): void
    {
        $this->assertStringContainsString('наступний імпорт', $this->message($factory));
    }

    #[DataProvider('refusals')]
    public function test_the_horizon_is_kept(string $factory): void
    {
        $this->assertStringContainsString('коли замовлення перестануть імпортуватися з легасі', $this->message($factory));
    }

    #[DataProvider('refusals')]
    public function test_where_to_fix_it_now_is_kept(string $factory): void
    {
        $this->assertStringContainsString('у старій адмінці (Webasyst) прокату', $this->message($factory));
    }

    #[DataProvider('refusals')]
    public function test_no_date_is_promised(string $factory): void
    {
        $this->assertDoesNotMatchRegularExpression('/\d{4}|\d{1,2}\.\d{1,2}/u', $this->message($factory));
    }

    public function test_the_card_of_an_imported_order_says_it_over_http(): void
    {
        $client = Client::create(['name' => 'Перенесений', 'phone' => '+38 (050) 100-20-30', 'phone_key' => '501002030', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Returned, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => 9002, 'number' => 9002,
        ]);
        $this->actingAs(User::factory()->fullAccess()->create());

        foreach ([OrderResource::getUrl('view', ['record' => $order]), OrderResource::getUrl('index').'?order='.$order->id] as $url) {
            $text = preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($this->get($url)->assertOk()->getContent(), ENT_QUOTES)));

            $this->assertStringContainsString('створене в цій адмінці, редагується тут як звичайно', $text, 'edit refusal');
            $this->assertStringContainsString('створене в цій адмінці, змінює статус тут як звичайно', $text, 'status refusal');
            $this->assertStringContainsString('Перенесене замовлення тут редагувати не можна', $text, 'the rule stays');
        }
    }
}
