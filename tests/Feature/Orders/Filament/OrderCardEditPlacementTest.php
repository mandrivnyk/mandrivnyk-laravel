<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter as P;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * docs/tasks/P-155-edit-is-not-a-state.md: the edit link is not a status, and
 * the sum in the list is not cut.
 *
 * Border of the proof for the width: a test sees the class the sum cell carries
 * and the rule in the stylesheet source, not the pixels the browser lays out. A
 * number cut by the browser ("4 0") is not visible in markup; that is read in a
 * browser.
 */
class OrderCardEditPlacementTest extends TestCase
{
    use RefreshDatabase;

    private function order(): Order
    {
        $client = Client::create(['name' => 'Кнопка Клієнт', 'phone' => '+38 (050) 100-20-30', 'phone_key' => '501002030', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '4000', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => null,
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($dom);
    }

    /** @return list<string> both places the card is drawn */
    private function urls(Order $order): array
    {
        return [OrderResource::getUrl('view', ['record' => $order]), OrderResource::getUrl('index').'?order='.$order->id];
    }

    public function test_the_edit_link_is_outside_the_block_of_statuses(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());

        foreach ($this->urls($order) as $url) {
            $xp = $this->xpath($this->get($url)->assertOk()->getContent());

            $this->assertSame(1, $xp->query('//a[@data-order-edit]')->length, $url);
            $this->assertSame(0, $xp->query('//*[contains(@class,"fi-orders-transition")]//a[@data-order-edit]')->length, 'the link is not among the statuses: '.$url);
            $this->assertSame(0, $xp->query('//*[contains(@class,"fi-orders-transition__button")][@data-order-edit]')->length);
            $this->assertStringContainsString('Редагувати замовлення', $xp->query('//a[@data-order-edit]')->item(0)->textContent);
        }
    }

    public function test_the_list_of_statuses_is_the_same_without_the_edit_link(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());
        $expected = array_map(fn ($target) => P::statusLabel($target), P::transitionTargets($order));
        $this->assertNotEmpty($expected);

        foreach ($this->urls($order) as $url) {
            $xp = $this->xpath($this->get($url)->assertOk()->getContent());
            $labels = [];
            foreach ($xp->query('//button[contains(@class,"fi-orders-transition__button")]') as $button) {
                $labels[] = trim($button->textContent);
            }
            $this->assertSame($expected, $labels, 'one button per status, no more: '.$url);
            // P-240: the ladder also shows the current step, once, and it is not a button.
            $this->assertSame(count($expected) + 1, $xp->query('//*[contains(@class,"fi-orders-transition__buttons")]/*')->length, 'nothing else in the block: '.$url);
            $this->assertSame(1, $xp->query('//*[contains(@class,"fi-orders-transition__buttons")]/*[@data-order-current-step][not(self::button)]')->length, $url);
        }
    }

    public function test_the_right_to_edit_hides_the_link_and_only_the_link(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());
        Gate::before(fn ($user, string $ability) => $ability === 'update' ? false : null);

        foreach ($this->urls($order) as $url) {
            $xp = $this->xpath($this->get($url)->assertOk()->getContent());
            $this->assertSame(0, $xp->query('//a[@data-order-edit]')->length, 'denied: '.$url);
            $this->assertGreaterThan(0, $xp->query('//button[contains(@class,"fi-orders-transition__button")]')->length, 'statuses stay: '.$url);
        }
    }

    public function test_the_right_to_transition_does_not_hide_the_link(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());
        Gate::before(fn ($user, string $ability) => $ability === 'transition' ? false : null);

        foreach ($this->urls($order) as $url) {
            $xp = $this->xpath($this->get($url)->assertOk()->getContent());
            $this->assertSame(1, $xp->query('//a[@data-order-edit]')->length, 'the link is under update, not transition: '.$url);
            $this->assertSame(0, $xp->query('//button[contains(@class,"fi-orders-transition__button")]')->length, 'statuses hidden: '.$url);
        }
    }

    public function test_the_right_to_edit_shows_the_link_when_granted(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());
        Gate::before(fn ($user, string $ability) => $ability === 'update' ? true : null);

        foreach ($this->urls($order) as $url) {
            $this->assertSame(1, $this->xpath($this->get($url)->assertOk()->getContent())->query('//a[@data-order-edit]')->length, $url);
        }
    }

    public function test_the_sum_cell_is_marked_and_the_stylesheet_forbids_wrapping_it(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());

        $xp = $this->xpath($this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent());
        $cells = $xp->query('//td[contains(@class,"adm-ord-sum")] | //*[contains(@class,"fi-ta-cell")][contains(@class,"adm-ord-sum")]');
        $this->assertSame(1, $cells->length, 'one marked cell for one row');
        $this->assertStringContainsString('4 000 грн', preg_replace('/\s+/u', ' ', $cells->item(0)->textContent));

        $css = file_get_contents(resource_path('css/filament/orders/order-card.css'));
        $this->assertMatchesRegularExpression('/\.fi-orders-col-list \.fi-ta-cell\.adm-ord-sum[^{]*\{[^}]*white-space:\s*nowrap;/s', $css);
    }

    public function test_no_column_of_the_list_was_given_up_for_the_sum(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());

        $html = $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent();
        $text = preg_replace('/\s+/u', ' ', strip_tags($html));
        foreach (['№', 'Дата', 'Телефон', 'Клієнт', 'Сума', 'Умови', 'Статус'] as $header) {
            $this->assertStringContainsString($header, $text, "column {$header} is still in the list");
        }
    }

    public function test_the_three_columns_stay_side_by_side(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());

        $xp = $this->xpath($this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent());
        $cols = [];
        foreach ($xp->query('//*[contains(@class,"fi-orders-screen")]//*[contains(@class,"fi-orders-col ")]') as $col) {
            $cols[] = preg_match('/fi-orders-col-(list|items|order)/', $col->getAttribute('class'), $m) ? $m[1] : '?';
        }
        $this->assertSame(['list', 'items', 'order'], $cols, 'list, lines and the order, in this order');

        $css = file_get_contents(resource_path('css/filament/orders/order-card.css'));
        preg_match('/@media \(min-width: 1200px\)\s*\{\s*\.fi-orders-screen[^{]*\{[^}]*grid-template-columns:\s*([^;]+);/s', $css, $m);
        $this->assertSame('minmax(var(--adm-ord-min, 31rem), var(--adm-ord-max, 41rem)) minmax(0, 1fr) minmax(16rem, 20rem)', $m[1] ?? null, 'three tracks side by side from 1200px');
    }
}
