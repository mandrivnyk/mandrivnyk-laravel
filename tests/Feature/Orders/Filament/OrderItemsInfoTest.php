<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter as P;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-250-the-order-card-shows-too-much.md: three shorter heads of the rental table, no "Ціна / Днів"
 * column (and no note that explains it), the explanations folded behind "Інфо", the client above the delivery
 * in the right column of the list screen. Everything goes over real HTTP.
 *
 * Border of the proof: the fold is Alpine's. These tests read the markup (the state it starts in, what it is
 * bound to, that the element is keyed by the order); that a press opens it and that the link is seen where
 * the eye falls is seen in a browser.
 */
class OrderItemsInfoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    private function order(array $overrides = []): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create(['name' => "Інфо Клієнт {$n}", 'phone' => sprintf('+38050%07d', $n), 'phone_key' => sprintf('50%07d', $n), 'source_site' => 'prokat']);

        return Order::create($overrides + [
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '1750', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function rental(Order $order): OrderItem
    {
        $location = Location::firstOrCreate(['code' => 'info-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $booking = RentalBooking::create([
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id, 'order_id' => $order->id, 'catalogue_product_id' => null,
            'quantity' => 1, 'date_from' => '2020-03-06', 'date_to' => '2020-03-09', 'billed_days' => 2, 'is_weekend' => true,
            'unit_price' => 875, 'total_price' => 1750, 'deposit_amount' => '3800', 'status' => BookingStatus::Returned, 'channel' => 'site',
        ]);

        return OrderItem::create([
            'order_id' => $order->id, 'rental_booking_id' => $booking->id, 'kind' => OrderItemKind::Rental,
            'name_snapshot' => 'Намет Denali', 'unit_price' => 875, 'quantity' => 1, 'total_price' => 1750,
        ]);
    }

    private function sale(Order $order): OrderItem
    {
        return OrderItem::create(['order_id' => $order->id, 'kind' => OrderItemKind::Sale, 'name_snapshot' => 'Шапка Kama', 'unit_price' => 803, 'quantity' => 1, 'total_price' => 803]);
    }

    private function page(Order $order): string
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        return $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    /** @return list<string> */
    private function heads(string $html, string $group): array
    {
        $out = [];
        foreach ($this->xpath($html)->query('//div[@data-group="'.$group.'"]//thead/tr/th') as $th) {
            $out[] = trim($th->textContent);
        }

        return $out;
    }

    public function test_the_three_heads_are_the_ones_the_owner_asked_for_and_the_column_is_gone(): void
    {
        $order = $this->order();
        $this->rental($order);
        $html = $this->page($order);

        $this->assertSame(['№', '', 'Назва', 'К-сть', 'Ціна', 'Сума', 'Строк', 'Вихідні', '30%', 'Застава'], $this->heads($html, 'rental'));
        foreach (['Бронь 30%, розрахунок', 'Застава, повертається', 'Ціна / Днів'] as $old) {
            $this->assertStringNotContainsString($old, $html);
        }
    }

    public function test_a_line_without_a_booking_fills_the_row_to_the_last_head(): void
    {
        $order = $this->order();
        $item = $this->rental($order);
        $item->update(['rental_booking_id' => null]);
        $html = $this->page($order);

        $xp = $this->xpath($html);
        $cells = 0;
        foreach ($xp->query('//div[@data-group="rental"]//tbody/tr[1]/td') as $td) {
            $cells += max(1, (int) $td->getAttribute('colspan'));
        }
        $this->assertSame(count($this->heads($html, 'rental')), $cells, 'colspan matches the heads left after the column went');
    }

    /** P-282: the term and its length are one cell, the dates first, the length in the muted span. */
    public function test_the_term_and_its_length_are_one_cell(): void
    {
        $order = $this->order();
        $this->rental($order);
        $xp = $this->xpath($this->page($order));

        $cells = $xp->query('//div[@data-group="rental"]//tbody/tr[1]/td');
        $this->assertSame(10, $cells->length, 'number (P-292), thumb, name, qty, price, sum, term, weekend, 30%, deposit');
        $term = $cells->item(6);
        $this->assertSame('06.03 — 09.03.2020 (2 дні)', trim(preg_replace('/\s+/u', ' ', $term->textContent)));
        $muted = $xp->query('.//span[contains(@class,"fi-orders-muted")]', $term);
        $this->assertSame(1, $muted->length);
        $this->assertSame('(2 дні)', trim($muted->item(0)->textContent), 'only the length is quiet');
        $this->assertStringStartsWith('06.03', trim($term->textContent), 'the dates come first');
    }

    public function test_the_word_for_days_agrees_with_the_number(): void
    {
        foreach ([1 => '1 день', 2 => '2 дні', 4 => '4 дні', 5 => '5 днів', 9 => '9 днів', 11 => '11 днів', 12 => '12 днів', 21 => '21 день', 22 => '22 дні', 62 => '62 дні', 67 => '67 днів'] as $n => $text) {
            $this->assertSame($text, P::days($n));
        }
    }

    public function test_no_sentence_is_left_that_explains_a_column_that_is_not_there(): void
    {
        $this->assertFalse(defined(P::class.'::PER_DAY_NOTE'), 'the note went with its column');
        $this->assertFalse(method_exists(P::class, 'perDay'), 'and the helper that only that column used');

        $order = $this->order();
        $this->rental($order);
        $html = $this->page($order);
        foreach (['Ціна / Днів', 'за одну одиницю', 'не вартість усього рядка'] as $needle) {
            $this->assertStringNotContainsString($needle, $html);
        }

    }

    public function test_the_notes_are_folded_by_default_behind_a_visible_info_link_under_the_rental_table(): void
    {
        $order = $this->order();
        $this->rental($order);
        $this->sale($order);
        $html = $this->page($order);
        $xp = $this->xpath($html);

        $root = $xp->query('//div[contains(@class,"fi-orders-groups")]')->item(0);
        $this->assertSame('{ info: false }', $root->getAttribute('x-data'), 'starts folded');

        $link = $xp->query('//*[@data-order-items-info]');
        $this->assertSame(1, $link->length);
        $this->assertSame('button', $link->item(0)->nodeName);
        $this->assertSame('Інфо', trim($link->item(0)->textContent));
        $this->assertSame('info = ! info', $link->item(0)->getAttribute('x-on:click'));
        $this->assertSame('false', $link->item(0)->getAttribute('aria-expanded'));
        $this->assertSame(1, $xp->query('//div[@data-group="rental"]//table/following-sibling::div[contains(@class,"adm-ord-info")]/*[@data-order-items-info]')->length, 'right under the rental table');

        $panel = $xp->query('//*[@data-order-items-info-panel]');
        $this->assertSame(1, $panel->length);
        $this->assertSame('info', $panel->item(0)->getAttribute('x-show'));
        $this->assertTrue($panel->item(0)->hasAttribute('x-cloak'), 'folded before Alpine has started too');
        $this->assertStringContainsString(P::PREPAYMENT_NOTE, $panel->item(0)->textContent, 'folded, not removed');
        $this->assertStringContainsString(P::DEPOSIT_UNKNOWN_HINT, $panel->item(0)->textContent);

        $css = file_get_contents(public_path('css/app/orders-order-card.css'));
        $this->assertSame(1, preg_match('/\.adm-ord-info__link\s*\{([^}]*)\}/', $css, $m));
        $this->assertStringContainsString('text-decoration: underline', $m[1], 'a link to see, not a tooltip');
    }

    public function test_the_empty_sale_group_keeps_its_word_outside_the_fold(): void
    {
        $order = $this->order();
        $this->rental($order);
        $xp = $this->xpath($this->page($order));

        $this->assertSame(0, $xp->query('//*[@data-order-items-info-panel]//*[contains(text(),"Позицій немає")]')->length);
        $this->assertSame(1, $xp->query('//div[@data-group="sale"]//p[contains(text(),"Позицій немає")]')->length);
    }

    public function test_the_fold_does_not_follow_the_reader_from_one_order_to_another(): void
    {
        $first = $this->order();
        $this->rental($first);
        $second = $this->order();
        $this->rental($second);
        $user = User::factory()->fullAccess()->create();
        $this->actingAs($user);

        $keys = [];
        foreach ([$first, $second] as $order) {
            foreach ([OrderResource::getUrl('view', ['record' => $order]), OrderResource::getUrl('index').'?order='.$order->id] as $url) {
                $root = $this->xpath($this->get($url)->assertOk()->getContent())->query('//div[contains(@class,"fi-orders-groups")]')->item(0);
                $this->assertSame('{ info: false }', $root->getAttribute('x-data'), 'every order opens folded: '.$url);
                $keys[$url] = $root->getAttribute('wire:key');
                $this->assertStringContainsString('order-items-'.$order->id, $keys[$url], 'the element is keyed by its order, so a new order is a new element for the morph');
            }
        }
        $this->assertCount(2, array_unique($keys), 'one key per order, the same on both screens');
    }

    public function test_an_order_of_sale_lines_alone_has_no_info_link(): void
    {
        $order = $this->order();
        $this->sale($order);
        $html = $this->page($order);

        $this->assertStringNotContainsString('data-order-items-info', $html);
        $this->assertStringNotContainsString(P::PREPAYMENT_NOTE, $html);
    }

    public function test_the_client_stands_above_the_delivery_in_the_right_column_of_the_list(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());
        $html = $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<h\d[^>]*fi-section-header-heading[^>]*>\s*<span[^>]*data-block-heading="client"[^>]*>\s*<span[^>]*data-heading-title[^>]*>(Клієнт)<\/span>/u', $html, $c, PREG_OFFSET_CAPTURE));
        $this->assertSame(1, preg_match('/<h\d[^>]*fi-section-header-heading[^>]*>\s*(Доставка)\s*<\/h\d>/u', $html, $d, PREG_OFFSET_CAPTURE));
        $this->assertSame(1, preg_match('/<h\d[^>]*fi-section-header-heading[^>]*>\s*(<span class="adm-ord-heading")/u', $html, $o, PREG_OFFSET_CAPTURE));
        $this->assertLessThan($c[1][1], $o[1][1], 'the order first');
        $this->assertLessThan($d[1][1], $c[1][1], 'then the client, then the delivery');
    }

    /**
     * P-250 / P-252 / P-240: the absolute number of queries one open of a card with a rental line, a sale
     * line and the labels costs. Measured on HEAD before the three changes and after them: the same number.
     */
    public function test_a_card_with_lines_costs_this_many_queries_and_reads_the_labels_once(): void
    {
        $order = $this->order();
        $this->rental($order);
        $this->sale($order);
        $this->actingAs(User::factory()->fullAccess()->create());
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();

        app(OrderStatusLabels::class)->forget();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(1, count(array_filter($log, fn (array $q): bool => str_contains($q['query'], 'order_status_labels'))), 'the labels are read once');
        $this->assertSame(7, count($log));
    }
}
