<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder as EditOrderPage;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\MakesDepositFixtures;
use Tests\TestCase;

/**
 * docs/tasks/P-152-deposit-shows-what-is.md: the edit form shows the deposit
 * WRITTEN in the order for a line that is still as saved, and today's rule only
 * for lines that are new or changed (what saving will write).
 */
class EditOrderDepositShowsStoredTest extends TestCase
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

    /** The order has one line: the product's used variant is 3800 when it is made. */
    private function order(): Order
    {
        static $n = 0;
        $product = $this->depositProduct('stored'.++$n, ['used' => 3800]);
        $client = Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);

        return (new CreateOrder)($this->manager, $client->id, null, [
            ['product_id' => $product->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1],
        ])->order->fresh();
    }

    /** The rule moves afterwards: the same product's used variant now costs 1000 and the share is 30. */
    private function ruleMoves(Order $order): void
    {
        CatalogueProductVariant::query()->where('catalogue_product_id', $order->items()->value('catalogue_product_id'))->update(['price' => 1000]);
        RentalShopSetting::current()->update(['deposit_document_percent' => 30, 'deposit_documents' => ['Паспорт'], 'deposit_forms' => ['Готівка']]);
    }

    private function html(Order $order): string
    {
        return $this->actingAs($this->manager)->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk()->getContent();
    }

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', trim(strip_tags(html_entity_decode($html, ENT_QUOTES))));
    }

    public function test_a_saved_line_shows_the_stored_deposit_over_http_after_the_rule_moved(): void
    {
        $order = $this->order();
        $this->ruleMoves($order);

        $html = $this->html($order);

        $this->assertMatchesRegularExpression('/data-line-deposit>\s*3 800 грн/u', $html, 'the line shows what is written');
        $this->assertMatchesRegularExpression('/data-deposit-full>\s*3 800 грн/u', $html);
        $this->assertDoesNotMatchRegularExpression('/data-line-deposit>\s*1 000 грн/u', $html, 'today\'s rule must not stand in for the stored number');
        $this->assertStringContainsString('(збережена)', $html);
    }

    public function test_where_the_stored_and_the_rule_part_ways_it_is_shown_beside_not_merged(): void
    {
        $order = $this->order();
        $this->ruleMoves($order);

        $html = $this->html($order);

        $this->assertMatchesRegularExpression('/data-line-deposit-today>\s*1 000 грн/u', $html);
        $this->assertMatchesRegularExpression('/data-deposit-today>\s*1 000 грн/u', $html);

        $this->assertDoesNotMatchRegularExpression('/data-line-deposit-today/u', $this->html($this->order()), 'no divergence, nothing extra on the screen');
    }

    public function test_the_order_keeps_its_own_terms_on_the_form_after_the_settings_changed(): void
    {
        $order = $this->order();
        $this->ruleMoves($order);

        $text = $this->text($this->html($order));

        $this->assertStringContainsString('З документом (50%)1 900 грн', $text, 'the share is the order\'s, applied to the stored sum');
        $this->assertStringContainsString('ДокументиВодійські права, Закордонний паспорт (біометричний)', $text);
        $this->assertStringContainsString('Форми внескуГотівка, Переказ на рахунок', $text);
        $this->assertStringNotContainsString('Паспорт,', $text);
    }

    public function test_a_new_line_in_the_edit_is_counted_by_the_rule_of_today(): void
    {
        $order = $this->order();
        $this->ruleMoves($order);
        $extra = $this->depositProduct('extra', ['used' => 700]);
        $this->actingAs($this->manager);

        $page = Livewire::test(EditOrderPage::class, ['record' => $order->id]);
        $items = $page->get('data.items');
        $items['new-1'] = ['item_id' => null, 'product_id' => $extra->id, 'quantity' => 2];
        $page->set('data.items', $items);

        $html = $page->html();
        $this->assertMatchesRegularExpression('/data-line-deposit>\s*3 800 грн/u', $html, 'the saved line still shows the stored number');
        $this->assertMatchesRegularExpression('/data-line-deposit>\s*1 400 грн/u', $html, 'the new line: 700 x 2 by today\'s rule');
        $this->assertMatchesRegularExpression('/data-deposit-full>\s*5 200 грн/u', $html, 'stored 3 800 + new 1 400');
    }

    public function test_a_changed_line_is_counted_by_the_rule_of_today_because_saving_will_write_it(): void
    {
        $order = $this->order();
        $this->ruleMoves($order);
        $this->actingAs($this->manager);

        $page = Livewire::test(EditOrderPage::class, ['record' => $order->id]);
        $items = $page->get('data.items');
        $key = array_key_first($items);
        $items[$key]['quantity'] = 2;
        $page->set('data.items', $items);

        $html = $page->html();
        $this->assertMatchesRegularExpression('/data-line-deposit>\s*2 000 грн/u', $html);
        $this->assertDoesNotMatchRegularExpression('/\(збережена\)/u', $html);

        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame('2000.00', RentalBooking::where('order_id', $order->id)->value('deposit_amount'), 'what the form showed is what was written');
    }

    public function test_saving_an_untouched_form_leaves_the_stored_deposit_alone(): void
    {
        $order = $this->order();
        $this->ruleMoves($order);
        $this->actingAs($this->manager);

        Livewire::test(EditOrderPage::class, ['record' => $order->id])->call('save')->assertHasNoFormErrors();

        $this->assertSame('3800.00', RentalBooking::where('order_id', $order->id)->value('deposit_amount'));
        $this->assertSame(50, (int) $order->fresh()->deposit_document_percent);
    }

    public function test_the_words_on_the_screen_say_what_is_shown(): void
    {
        $order = $this->order();

        $text = $this->text($this->html($order));

        $this->assertStringContainsString('Застава замовлення', $text);
        $this->assertStringContainsString('Збережені позиції показують заставу, записану в замовленні, і зберігання її не міняє.', $text);
        $this->assertStringContainsString('Нові й змінені позиції рахуються за правилом на сьогодні', $text);
        $this->assertStringNotContainsString('Це правило на сьогодні. У вже збереженого', $text, 'the old wording said the opposite of what is shown');

        $create = $this->actingAs($this->manager)->get(OrderResource::getUrl('create'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-deposit-edit-note', $create, 'the create form has nothing saved to speak of');
    }
}
