<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderStatusLabel;
use App\Modules\Orders\Numbering\OrderNumber;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-240-the-status-is-found-not-seen.md: the title of the "Замовлення" block carries the
 * number and, right after it, the status (colour and icon from the owner's data); the ladder shows the
 * current step, which is not a button. Everything goes over real HTTP.
 *
 * P-240 (addition) and P-252: the buttons of the other steps stand in the title, and the block is dragged
 * by its grip only, a real element that is the icon of the Section. The tests read the markup and press a
 * button over HTTP. That the title stays on one line, that the buttons wrap on a narrow screen and that a
 * press on a button never starts a drag is seen in a browser: here the drag is only proved to be wired to
 * `.adm-ord-grip`, with the title and its buttons outside the handle.
 */
class OrderHeadingTest extends TestCase
{
    use RefreshDatabase;

    private function order(array $attributes = []): Order
    {
        $client = Client::create(['name' => 'Заголовок Клієнт', 'phone' => '+38 (050) 100-20-31', 'phone_key' => '501002031', 'source_site' => 'prokat']);

        return Order::create($attributes + [
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function migrated(int $number = 2047): Order
    {
        return $this->order(['legacy_id' => $number, 'number' => $number, 'status' => OrderStatus::Returned]);
    }

    private function viewPage(Order $order): string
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

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', trim(strip_tags($html)));
    }

    private function heading(string $html): string
    {
        $this->assertSame(1, preg_match('/<h\d[^>]*fi-section-header-heading[^>]*>\s*(<span class="adm-ord-heading".*?)<\/h\d>/su', $html, $m), 'the title of the block');

        return $m[1];
    }

    /** The title without the buttons of the other steps: the number and the status as the words say it. */
    private function headText(string $heading): string
    {
        return $this->text(preg_replace('/<span class="fi-orders-transition__buttons".*?<\/span>/su', '', $heading));
    }

    public function test_the_title_of_a_real_order_has_the_number_and_right_after_it_the_status(): void
    {
        $html = $this->viewPage($this->migrated());
        $heading = $this->heading($html);

        $this->assertSame('Замовлення #1002047 Здано', $this->text($heading), 'an imported order has no ladder, so nothing but the number and the status');
        $this->assertLessThan(strpos($heading, 'data-order-heading-status'), strpos($heading, 'data-order-heading-number'), 'number first');
        $this->assertSame(1, substr_count($html, 'data-order-heading-number'), 'said once, not twice');
    }

    public function test_the_number_and_the_status_are_gone_from_the_facts(): void
    {
        $html = $this->viewPage($this->migrated());

        $this->assertStringNotContainsString('<dt>Номер</dt>', $html);
        $this->assertStringNotContainsString('<dt>Статус</dt>', $html);
        $this->assertSame(0, $this->xpath($html)->query('//dl[contains(@class,"fi-orders-facts")]//*[contains(@class,"fi-orders-status")]')->length, 'no second badge among the facts');
        foreach (['Дата', 'Канал', 'Разом до сплати', 'Знижка', 'Коментар'] as $kept) {
            $this->assertStringContainsString('<dt>'.$kept.'</dt>', $html, 'the other facts stay');
        }
    }

    public function test_an_order_without_a_number_keeps_the_plain_word_and_no_paragraph_about_it(): void
    {
        $html = $this->viewPage($this->order());

        $this->assertSame('Замовлення У роботі', $this->headText($this->heading($html)));
        $this->assertStringNotContainsString('Номера ще немає', $html);
        $this->assertStringNotContainsString('стара система', $html);
    }

    public function test_a_provisional_number_stays_marked_in_words(): void
    {
        $html = $this->viewPage($this->order(['number' => OrderNumber::PROVISIONAL_FROM]));

        $this->assertSame('Замовлення '.OrderNumber::format(OrderNumber::PROVISIONAL_FROM).' (провізорний) У роботі', $this->headText($this->heading($html)));
        $this->assertStringContainsString('data-order-provisional-note', $html, 'the warning to the manager is not lost with the row');
    }

    /**
     * P-252: the handle of Sortable is the grip, in EVERY block of the card, not the header. The grip is the
     * first child of the header (the icon of the Section), says in words what it is, and the title with its
     * buttons lies outside it.
     */
    public function test_the_blocks_are_dragged_by_the_grip_and_every_block_has_one(): void
    {
        $html = $this->viewPage($this->order());
        $xp = $this->xpath($html);
        $script = html_entity_decode($html, ENT_QUOTES);

        $this->assertStringContainsString("handle: '.adm-ord-grip'", $script, 'P-252: the handle');
        $this->assertStringNotContainsString("handle: '.fi-section-header'", $script, 'not the whole header any more');

        $blocks = $xp->query('//*[@data-card-block]');
        $this->assertSame(6, $blocks->length, 'all six blocks of the card');
        foreach ($blocks as $block) {
            $key = $block->getAttribute('data-card-block');
            $grips = $xp->query('.//*[contains(@class,"adm-ord-grip")]', $block);
            $this->assertSame(1, $grips->length, 'one grip in the block '.$key);
            $this->assertSame('Перетягнути блок', $grips->item(0)->getAttribute('title'), 'the grip says what it is: '.$key);
            $this->assertSame(1, $xp->query('.//header[contains(@class,"fi-section-header")]/*[1]//*[contains(@class,"adm-ord-grip")]', $block)->length, 'the grip is first in the header: '.$key);
            $this->assertSame(0, $xp->query('.//*[contains(@class,"fi-section-header-heading")]//*[contains(@class,"adm-ord-grip")]', $block)->length, 'the grip is not part of the title: '.$key);
        }
        $this->assertSame(6, substr_count($html, 'data-order-card-grip'));
    }

    public function test_nothing_in_the_title_is_a_handle_and_the_buttons_are_outside_the_grip(): void
    {
        $xp = $this->xpath($this->viewPage($this->order()));

        $this->assertSame(1, $xp->query('//*[@data-card-block="order"]//*[contains(@class,"fi-section-header-heading")]//*[@class="adm-ord-heading"]')->length);
        $this->assertSame(0, $xp->query('//*[@class="adm-ord-heading"]//*[contains(@class,"adm-ord-grip") or @draggable]')->length, 'no handle inside the title');
        $this->assertSame(0, $xp->query('//*[contains(@class,"adm-ord-grip")]//*')->length, 'the grip holds only its glyph, no control');
    }

    public function test_colour_and_icon_come_from_the_data_not_from_the_code(): void
    {
        $order = $this->order(['status' => OrderStatus::Issued]);

        OrderStatusLabel::where('code', 'issued')->sole()->update(['color' => 'danger', 'icon' => 'heroicon-o-truck']);
        $html = $this->viewPage($order);
        $this->assertStringContainsString('fi-orders-status--danger', $this->heading($html));
        $this->assertStringContainsString('data-order-heading-icon', $this->heading($html));

        OrderStatusLabel::where('code', 'issued')->sole()->update(['color' => 'success', 'icon' => 'heroicon-o-flag']);
        $html = $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $this->assertStringContainsString('fi-orders-status--success', $this->heading($html));
        $this->assertStringNotContainsString('fi-orders-status--danger', $this->heading($html));
    }

    public function test_grey_without_an_icon_is_a_working_case(): void
    {
        $this->assertSame(7, OrderStatusLabel::where('color', 'gray')->whereNull('icon')->count(), 'the seeded state: every status grey, no icon');

        $heading = $this->heading($this->viewPage($this->order()));

        $this->assertStringContainsString('fi-orders-status--gray', $heading);
        $this->assertStringNotContainsString('data-order-heading-icon', $heading);
        $this->assertStringNotContainsString('<svg', $heading);
        $this->assertSame('Замовлення У роботі', $this->headText($heading), 'the status is still there, in words');
    }

    public function test_the_ladder_stands_in_the_title_the_current_step_first_and_it_is_not_a_button(): void
    {
        $html = $this->viewPage($this->order());
        $xp = $this->xpath($html);

        $row = $xp->query('//*[@class="adm-ord-heading"]/*');
        $this->assertSame(3, $row->length, 'the number, the status, and the group of buttons');
        $this->assertSame('data-order-heading-number', $this->firstMarker($row->item(0)));
        $this->assertSame(1, $xp->query('//*[@class="adm-ord-heading"]/*[2][@data-order-heading-status][@data-order-current-step]')->length, 'the status is where we stand, right after the number');

        $buttons = $xp->query('//*[@class="adm-ord-heading"]/*[contains(@class,"fi-orders-transition__buttons")]/*');
        $this->assertSame(6, $buttons->length, 'the six other steps');
        $this->assertSame(6, $xp->query('//*[@class="adm-ord-heading"]//button[contains(@class,"fi-orders-transition__button")]')->length, 'all of them can be pressed');

        $current = $xp->query('//*[@data-order-current-step]');
        $this->assertSame(1, $current->length);
        $this->assertSame('span', $current->item(0)->nodeName);
        $this->assertSame('step', $current->item(0)->getAttribute('aria-current'));
        $this->assertSame('У роботі', trim($current->item(0)->textContent));
        $this->assertSame('', $current->item(0)->getAttribute('wire:click'));
        $this->assertStringNotContainsString("status: 'processing'", $html, 'no way to move an order to where it already is');
    }

    private function firstMarker(\DOMNode $node): string
    {
        foreach (['data-order-heading-number', 'data-order-heading-status'] as $marker) {
            if ($node instanceof \DOMElement && $node->hasAttribute($marker)) {
                return $marker;
            }
        }

        return '';
    }

    /** P-240 (addition): the section "Перевести в стан" went out of the body; it moved, it was not copied. */
    public function test_the_ladder_moved_out_of_the_body_and_is_not_said_twice(): void
    {
        $html = $this->viewPage($this->order());
        $xp = $this->xpath($html);

        $this->assertStringNotContainsString('Перевести в стан', $html);
        $this->assertSame(0, $xp->query('//*[contains(@class,"fi-orders-transition__title")]')->length);
        $this->assertSame(1, $xp->query('//*[contains(@class,"fi-orders-transition__buttons")]')->length, 'one group of buttons on the page');
        $this->assertSame(0, $xp->query('//*[contains(@class,"fi-section-content")]//button[contains(@class,"fi-orders-transition__button")]')->length, 'none in the body of the block');
        $this->assertSame(6, $xp->query('//button[contains(@class,"fi-orders-transition__button")]')->length, 'six on the page, not twelve');
    }

    /**
     * P-240 (addition): a button in the title is pressed. Over HTTP: the argument is read from the
     * button's own `wire:click`, then the action is mounted with it and confirmed, as the browser does.
     */
    public function test_a_button_in_the_title_is_pressed_and_moves_the_order(): void
    {
        $order = $this->order();
        $html = $this->viewPage($order);

        $this->assertSame(1, preg_match('/<button[^>]*wire:click="mountAction\(\'transition\', \{ status: \'([a-z_]+)\' \}\)"[^>]*>\s*Видано\s*<\/button>/su', $html, $m), 'the button "Видано" in the title');
        $this->assertSame(OrderStatus::Issued->value, $m[1]);
        $this->assertSame(0, preg_match('/<button[^>]*fi-orders-transition__button[^>]*\bdisabled\b/', $html), 'none is disabled');

        // Every button carries the status it is named after: a label on one step must not move the order to another.
        $this->assertSame(6, preg_match_all('/<button[^>]*wire:click="mountAction\(\'transition\', \{ status: \'([a-z_]+)\' \}\)"[^>]*>\s*(.*?)\s*<\/button>/su', $html, $all, PREG_SET_ORDER));
        foreach ($all as [, $value, $label]) {
            $this->assertSame(OrderCardPresenter::statusLabel(OrderStatus::from($value)), $label);
        }
        $this->assertCount(6, array_unique(array_column($all, 1)), 'six different targets');

        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $snaps);
        $snapshot = null;
        foreach ($snaps[1] as $raw) {
            $decoded = html_entity_decode($raw, ENT_QUOTES);
            if (str_ends_with(json_decode($decoded, true)['memo']['name'], 'ViewOrder')) {
                $snapshot = $decoded;
            }
        }
        $this->assertNotNull($snapshot);

        $post = fn (string $snapshot, array $calls) => $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => $calls]]])->assertOk()->json('components.0.snapshot');

        $mounted = $post($snapshot, [['path' => '', 'method' => 'mountAction', 'params' => ['transition', ['status' => $m[1]], []]]]);
        $post($mounted, [['path' => '', 'method' => 'callMountedAction', 'params' => [[]]]]);

        $this->assertSame(OrderStatus::Issued, $order->fresh()->status);
    }

    public function test_an_imported_order_has_no_ladder_at_all(): void
    {
        $html = $this->viewPage($this->migrated());

        $this->assertStringNotContainsString('data-order-current-step', $html);
        $this->assertStringNotContainsString('fi-orders-transition__buttons', $html);
    }

    /**
     * P-240: the absolute number of queries one open of the card costs, the labels read once. Measured
     * before and after the change (see the report); the change must not add a query.
     */
    public function test_the_card_costs_this_many_queries_and_reads_the_labels_once(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();

        app(OrderStatusLabels::class)->forget();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(1, count(array_filter($log, fn (array $q): bool => str_contains($q['query'], 'order_status_labels'))), 'the labels are read once');
        $this->assertSame(6, count($log));
    }

    public function test_the_title_wraps_under_the_number_and_the_published_copy_is_current(): void
    {
        $css = file_get_contents(public_path('css/app/orders-order-card.css'));

        $this->assertSame(1, preg_match('/\.adm-ord-heading\s*\{([^}]*)\}/', $css, $m), 'a rule for the title');
        $this->assertStringContainsString('flex-wrap: wrap', $m[1], 'does not fit: the status goes under the number');
        $this->assertSame(md5_file(resource_path('css/filament/orders/order-card.css')), md5_file(public_path('css/app/orders-order-card.css')), 'M-19: the published copy is current');
    }

    /**
     * P-252 replaced the grip that was ::before text of the heading by an element, so the block-box trouble
     * that broke the line after it (P-240) is gone with it: the title is the only thing inside the heading.
     * A test cannot count lines: it pins the facts the single row follows from. That the grip, the title
     * and the buttons stand on one row is seen in a browser.
     */
    public function test_the_grip_is_an_element_and_no_longer_a_pseudo_element_of_the_heading(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());
        $xp = $this->xpath($this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent());

        $this->assertSame(1, $xp->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' fi-section-header-heading ')]/span[contains(concat(' ', normalize-space(@class), ' '), ' adm-ord-heading ')]")->length, 'the title is a direct child of the heading');

        $css = file_get_contents(public_path('css/app/orders-order-card.css'));
        $this->assertStringNotContainsString('fi-section-header-heading::before', $css, 'the grip is not text of the heading any more');
        $this->assertStringNotContainsString(':has(> .adm-ord-heading)', $css, 'the heading is not made a flex row to keep a pseudo-element company');
        $this->assertSame(1, preg_match('/\.adm-ord-grip\s*\{([^}]*)\}/', $css, $grip), 'a rule for the grip');
        $this->assertStringContainsString('cursor: grab', $grip[1], 'only the grip says grab');
        $this->assertStringNotContainsString('.fi-section-header {', $css, 'the header has no cursor of its own');
        $this->assertDoesNotMatchRegularExpression('/\.adm-ord-draggable\s+\.fi-section-header\s*\{/', $css, 'the rest of the header keeps the plain cursor');
        $this->assertSame(1, preg_match('/\.adm-ord-heading \.fi-orders-transition__buttons\s*\{([^}]*)\}/', $css, $row), 'the buttons are items of the title row');
        $this->assertStringContainsString('display: contents', $row[1]);
    }
}
