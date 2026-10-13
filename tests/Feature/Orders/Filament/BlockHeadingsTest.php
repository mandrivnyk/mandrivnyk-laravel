<?php

namespace Tests\Feature\Orders\Filament;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Models\User;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Enums\DepositKind;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesDepositFixtures;
use Tests\TestCase;

/**
 * docs/tasks/P-254-block-headings-carry-the-main-fact.md: the title of a block carries its main fact, and
 * the three blocks that do it (order, client, deposit) share ONE template and ONE row. Everything is read
 * from the page a person gets over real HTTP. That the row wraps between the facts and not between the grip
 * and the title is seen in a browser; here the markup it follows from is pinned.
 */
class BlockHeadingsTest extends TestCase
{
    use MakesDepositFixtures;
    use RefreshDatabase;

    private function client(string $name = 'Ірина Мельник', string $phone = '+38 (063) 555-44-33', string $key = '635554433'): Client
    {
        return Client::create(['name' => $name, 'phone' => $phone, 'phone_key' => $key, 'source_site' => 'prokat']);
    }

    private function order(?Client $client = null, array $attributes = []): Order
    {
        return Order::create($attributes + [
            'site' => 'prokat', 'customer_id' => ($client ?? $this->client())->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function viewUrl(Order $order): string
    {
        return OrderResource::getUrl('view', ['record' => $order]);
    }

    private function viewPage(Order $order): string
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        return $this->get($this->viewUrl($order))->assertOk()->getContent();
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    private function text(\DOMNode|string $node): string
    {
        $text = is_string($node) ? strip_tags($node) : $node->textContent;

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /** The block of the card by its key. */
    private function block(DOMXPath $xp, string $key): \DOMNode
    {
        $found = $xp->query('//*[@data-card-block="'.$key.'"]');
        $this->assertSame(1, $found->length, "block {$key}");

        return $found->item(0);
    }

    private function row(DOMXPath $xp, string $key): \DOMNode
    {
        $row = $xp->query('.//*[@data-block-heading]', $this->block($xp, $key));
        $this->assertSame(1, $row->length, "one title row in the block {$key}");

        return $row->item(0);
    }

    /** @return list<string> */
    private function factsOf(DOMXPath $xp, \DOMNode $row): array
    {
        $out = [];
        foreach ($xp->query('./*[@data-heading-fact]', $row) as $fact) {
            $out[$fact->getAttribute('data-heading-fact')] = $this->text($fact);
        }

        return $out;
    }

    private function bodyOf(DOMXPath $xp, string $key): ?\DOMNode
    {
        return $xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " fi-section-content-ctn ")]', $this->block($xp, $key))->item(0);
    }

    public function test_the_three_blocks_are_drawn_by_one_template(): void
    {
        $dir = resource_path('views/filament/orders');
        $drawing = [];
        foreach (glob($dir.'/*.blade.php') as $file) {
            if (preg_match('/class="[^"]*adm-ord-(heading|blockhead)\b/', file_get_contents($file))) {
                $drawing[] = basename($file);
            }
        }
        $this->assertSame(['block-heading.blade.php'], $drawing, 'only the shared shell draws the row of a title');

        foreach (['order-heading', 'client-heading', 'deposit-heading'] as $view) {
            $this->assertStringContainsString("@component('filament.orders.block-heading'", file_get_contents($dir.'/'.$view.'.blade.php'), $view.' goes through the shell');
        }

        $xp = $this->xpath($this->viewPage($this->order()));
        foreach (['order', 'client', 'deposit'] as $key) {
            $row = $this->row($xp, $key);
            $this->assertSame($key, $row->getAttribute('data-block-heading'));
            $this->assertSame('span', $row->nodeName);
            $this->assertSame(1, $xp->query('./*[1][@data-heading-title]', $row)->length, "the title is the first item of the row: {$key}");
            $this->assertSame(1, $xp->query('./ancestor::*[contains(@class,"fi-section-header-heading")]', $row)->length, "the row is the title of the Section: {$key}");
            $this->assertSame(0, $xp->query('.//*[contains(@class,"adm-ord-grip")]', $row)->length, "the grip is outside the row: {$key}");
        }
    }

    public function test_the_client_block_carries_name_and_phone_but_not_its_number_in_its_title_and_the_body_is_empty(): void
    {
        $client = $this->client();
        $html = $this->viewPage($this->order($client));
        $xp = $this->xpath($html);
        $row = $this->row($xp, 'client');

        $this->assertSame('Клієнт', $this->text($xp->query('./*[1]', $row)->item(0)));
        $facts = $this->factsOf($xp, $row);
        $this->assertSame('Ірина Мельник', $facts['name']);
        $this->assertSame('+38 (063) 555-44-33', $facts['phone']);
        $this->assertArrayNotHasKey('number', $facts);
        $this->assertSame(['new-client', 'name', 'phone'], array_keys($facts), 'name and phone, the mark of a new client; no number');
        $this->assertStringNotContainsString('Клієнт №', $this->text($row));
        $this->assertStringNotContainsString('Клієнт №', $this->text($this->block($xp, 'client')));

        $this->assertNull($this->bodyOf($xp, 'client'), 'no content container at all: no empty frame and no padding');
        $block = $this->text($this->block($xp, 'client'));
        $this->assertSame(1, substr_count($block, 'Ірина Мельник'), 'moved, not copied: said once');
        $this->assertSame(1, substr_count($block, '+38 (063) 555-44-33'));
        $this->assertSame(0, $xp->query('.//*[contains(@class,"fi-orders-facts")]', $this->block($xp, 'client'))->length, 'no list of facts left in the body');
        $this->assertStringNotContainsString('<dt>Імʼя</dt>', $html);
        $this->assertStringNotContainsString('<dt>Клієнт №</dt>', $html);
    }

    public function test_a_client_who_is_not_in_the_base_is_said_in_the_title(): void
    {
        $order = $this->order($client = $this->client());
        Schema::withoutForeignKeyConstraints(fn () => $client->delete());
        $xp = $this->xpath($this->viewPage($order));

        $facts = $this->factsOf($xp, $this->row($xp, 'client'));
        $this->assertSame(['no-client' => 'Клієнта із цим номером у базі немає.'], $facts);
        $this->assertNull($this->bodyOf($xp, 'client'));
        $this->assertSame(1, substr_count($this->text($this->block($xp, 'client')), 'у базі немає'));
    }

    public function test_the_mark_of_a_new_client_stands_among_the_facts(): void
    {
        $xp = $this->xpath($this->viewPage($this->order()));

        $this->assertArrayHasKey('new-client', $this->factsOf($xp, $this->row($xp, 'client')));
    }

    public function test_the_deposit_title_carries_what_the_client_left_with_its_value_and_the_body_keeps_the_rest(): void
    {
        $this->depositLocation();
        $user = User::factory()->fullAccess()->create();
        $client = $this->client();
        $line = ['product_id' => $this->depositProduct('s1', ['used' => 3800])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1];
        $order = $this->markIssued((new CreateOrder)($user, $client->id, null, [$line])->order->fresh());
        $this->actingAs($user);

        $xp = $this->xpath($this->get($this->viewUrl($order))->assertOk()->getContent());
        $row = $this->row($xp, 'deposit');
        $this->assertSame('Що лишив клієнт: Заставу ще не взято.', $this->text($xp->query('./*[@data-order-deposits-taken]', $row)->item(0)));
        $this->assertSame(1, $xp->query('.//*[@data-deposit-none-taken]', $row)->length);

        (new TakeDeposit)($order, DepositKind::Cash, $user, 3800);
        $html = $this->get($this->viewUrl($order))->assertOk()->getContent();
        $xp = $this->xpath($html);
        $row = $this->row($xp, 'deposit');

        $fact = $xp->query('./*[@data-order-deposits-taken]', $row)->item(0);
        $this->assertSame('Що лишив клієнт: Готівка 3 800 грн', $this->text($fact), 'the label comes WITH the value it names');
        $this->assertSame(0, $xp->query('.//*[@data-deposit-none-taken]', $row)->length);

        $body = $this->bodyOf($xp, 'deposit');
        $this->assertNotNull($body);
        $bodyText = $this->text($body);
        $this->assertStringNotContainsString('Що лишив клієнт', $bodyText, 'moved, not copied');
        $this->assertStringNotContainsString('ще не взято', $bodyText);
        $this->assertStringContainsString('За правилом', $bodyText, 'the rule stays in the body');
        $this->assertSame(1, substr_count($html, 'Що лишив клієнт:'), 'the line stands once on the page');
        foreach (['data-deposit-return', 'data-deposit-withhold', 'data-deposit-take', 'data-deposit-row'] as $stays) {
            $this->assertSame(1, $xp->query('.//*[@'.$stays.']', $body)->length, "{$stays} stays in the body: a button belongs to its row");
            $this->assertSame(0, $xp->query('.//*[@'.$stays.']', $row)->length, "{$stays} is not in the title");
        }
    }

    public function test_the_deposit_title_on_an_order_without_rental_lines_still_says_what_is_left(): void
    {
        $xp = $this->xpath($this->viewPage($this->order()));

        $this->assertSame('Що лишив клієнт: Заставу ще не взято.', $this->text($xp->query('./*[@data-order-deposits-taken]', $this->row($xp, 'deposit'))->item(0)));
    }

    public function test_the_facts_are_items_of_the_one_row_which_wraps_between_them(): void
    {
        $xp = $this->xpath($this->viewPage($this->order()));

        foreach (['client', 'deposit'] as $key) {
            $row = $this->row($xp, $key);
            $this->assertSame(0, $xp->query('./*[not(@data-heading-title) and not(@data-heading-fact)]', $row)->length, "every item of the row is the title or a fact: {$key}");
            $this->assertSame(0, $xp->query('./*/*[@data-heading-fact]', $row)->length, "no fact is nested in a second wrapper that would hold the wrap back: {$key}");
        }

        $css = file_get_contents(public_path('css/app/orders-order-card.css'));
        $this->assertSame(1, preg_match('/\.adm-ord-blockhead,\s*\.adm-ord-heading\s*\{([^}]*)\}/', $css, $m), 'ONE rule for the rows of all three blocks');
        $this->assertStringContainsString('display: flex', $m[1]);
        $this->assertStringContainsString('flex-wrap: wrap', $m[1], 'the row wraps between its items');
        $this->assertSame(1, preg_match('/\.adm-ord-heading__fact\s*\{([^}]*)\}/', $css, $fact));
        $this->assertStringNotContainsString('white-space: nowrap', $fact[1], 'a fact breaks inside itself, it is not pushed under the title as a whole');
        $this->assertStringContainsString('overflow-wrap: anywhere', $fact[1]);
        $this->assertSame(md5_file(resource_path('css/filament/orders/order-card.css')), md5_file(public_path('css/app/orders-order-card.css')), 'M-19: the published copy is current');
    }

    public function test_the_list_screen_draws_the_client_title_in_its_side_column_too(): void
    {
        $client = $this->client();
        $order = $this->order($client);
        $this->actingAs(User::factory()->fullAccess()->create());

        $html = $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent();
        $xp = $this->xpath($html);

        $row = $xp->query('//*[@data-block-heading="client"]');
        $this->assertSame(1, $row->length);
        $facts = $this->factsOf($xp, $row->item(0));
        $this->assertSame('Ірина Мельник', $facts['name']);
        $this->assertArrayNotHasKey('number', $facts);
        $this->assertStringNotContainsString('Клієнт №', $html);
    }

    /**
     * ADR 0031 / P-248: the move into the title changes nothing in who sees the client. The page is the same
     * gate as before: no right to orders, no card and no name. A role with the right to orders sees the
     * name and the phone where it saw them before (the body); the power "Клієнти та їхні дані" does not gate
     * the card today, neither before this card nor after it (see the report).
     */
    public function test_who_sees_the_client_is_what_it_was_before_the_move(): void
    {
        $order = $this->order();
        $make = fn (array $powers): User => User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Роль '.implode('-', array_map(fn ($p) => $p->value, $powers)).rand(), $powers)->code]);

        foreach ([[Power::Clients], [Power::Rental, Power::Deposits], []] as $powers) {
            $this->actingAs($make($powers));
            $this->get($this->viewUrl($order))->assertForbidden();
            $response = $this->get(OrderResource::getUrl('index').'?order='.$order->id);
            $this->assertStringNotContainsString('Ірина Мельник', $response->getContent(), 'no right to orders: no name on the list screen either');
            $this->assertStringNotContainsString('+38 (063) 555-44-33', $response->getContent());
        }

        foreach ([[Power::Orders], [Power::Orders, Power::Clients]] as $powers) {
            $this->actingAs($make($powers));
            $xp = $this->xpath($this->get($this->viewUrl($order))->assertOk()->getContent());
            $facts = $this->factsOf($xp, $this->row($xp, 'client'));
            $this->assertSame('Ірина Мельник', $facts['name']);
            $this->assertSame('+38 (063) 555-44-33', $facts['phone']);
        }
    }

    /**
     * The title reads the deposits the body reads: one query on `deposits` per open of the card, not two.
     * (The whole card is pinned in absolute numbers by OrderHeadingTest and OrderItemsInfoTest.)
     */
    public function test_the_title_and_the_body_of_the_deposit_share_one_read_of_the_deposits(): void
    {
        $this->depositLocation();
        $user = User::factory()->fullAccess()->create();
        $line = ['product_id' => $this->depositProduct('s1', ['used' => 3800])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1];
        $order = $this->markIssued((new CreateOrder)($user, $this->client()->id, null, [$line])->order->fresh());
        (new TakeDeposit)($order, DepositKind::Cash, $user, 3800);
        $this->actingAs($user);
        $this->get($this->viewUrl($order))->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($this->viewUrl($order))->assertOk();
        $reads = array_filter(DB::getQueryLog(), fn (array $q): bool => preg_match('/from `deposits`/', $q['query']) === 1);
        DB::disableQueryLog();

        $this->assertCount(1, $reads);
    }

    /**
     * P-266: the name in the title of the "Клієнт" block is the way to the card of THAT client. Two clients
     * and two orders, so a link that led to the wrong one (the first, the order's own id) would be seen.
     */
    public function test_the_name_is_a_link_to_the_card_of_this_very_client(): void
    {
        $this->order($this->client('Перший Клієнт', '+38 (050) 000-00-01', '500000001'));
        $client = $this->client('Другий Клієнт', '+38 (050) 000-00-02', '500000002');
        $order = $this->order($client);
        $xp = $this->xpath($this->viewPage($order));
        $row = $this->row($xp, 'client');

        $links = $xp->query('.//a', $row);
        $this->assertSame(1, $links->length, 'one link in the title, the name');
        $this->assertSame(1, $xp->query('./*[@data-heading-fact="name"]/a[@data-client-link]', $row)->length, 'inside the name fact');
        $this->assertSame('Другий Клієнт', $this->text($links->item(0)));
        $this->assertSame(ClientResource::getUrl('view', ['record' => $client]), $links->item(0)->getAttribute('href'));
        $this->assertSame(0, $xp->query('./*[@data-heading-fact="phone"]//a', $row)->length, 'the phone stays text');
        $this->assertSame(['new-client', 'name', 'phone'], array_keys($this->factsOf($xp, $row)), 'the facts are as they were');

        $this->get($links->item(0)->getAttribute('href'))->assertOk()->assertSee('Другий Клієнт')->assertDontSee('Перший Клієнт');
    }

    public function test_a_client_who_is_not_in_the_base_has_no_link(): void
    {
        $order = $this->order($client = $this->client());
        Schema::withoutForeignKeyConstraints(fn () => $client->delete());
        $xp = $this->xpath($this->viewPage($order->fresh()));

        $this->assertSame(0, $xp->query('.//a', $this->row($xp, 'client'))->length);
        $this->assertSame(0, $xp->query('//*[@data-client-link]')->length);
    }

    /**
     * Chosen: a role without "Клієнти та їхні дані" keeps the name as plain text and gets no link. The power
     * does not gate the order card (see the test above), so the name is still shown to the roles that saw it
     * before; only the way to a refusal is taken away.
     */
    public function test_a_role_without_the_clients_power_sees_the_name_but_no_link_to_a_refusal(): void
    {
        $order = $this->order();
        $make = fn (array $powers): User => User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Роль '.implode('-', array_map(fn ($p) => $p->value, $powers)).rand(), $powers)->code]);
        $href = ClientResource::getUrl('view', ['record' => $order->customer_id]);

        $this->actingAs($make([Power::Orders]));
        $xp = $this->xpath($this->get($this->viewUrl($order))->assertOk()->getContent());
        $this->assertSame(0, $xp->query('.//a', $this->row($xp, 'client'))->length, 'no link');
        $this->assertSame('Ірина Мельник', $this->factsOf($xp, $this->row($xp, 'client'))['name'], 'the name is there');
        $this->get($href)->assertForbidden();

        $this->actingAs($make([Power::Orders, Power::Clients]));
        $xp = $this->xpath($this->get($this->viewUrl($order))->assertOk()->getContent());
        $this->assertSame($href, $xp->query('.//a', $this->row($xp, 'client'))->item(0)->getAttribute('href'));
        $this->get($href)->assertOk();
    }

    /** The side column of the list screen draws the same title, so it carries the same link. */
    public function test_the_list_screen_title_carries_the_link_too(): void
    {
        $order = $this->order($client = $this->client());
        $this->actingAs(User::factory()->fullAccess()->create());
        $xp = $this->xpath($this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent());

        $this->assertSame(ClientResource::getUrl('view', ['record' => $client]), $xp->query('//*[@data-block-heading="client"]//a[@data-client-link]')->item(0)->getAttribute('href'));
    }

    /**
     * P-266, "a click on the name does not start a drag" and "a drag by the grip does not open the client".
     * Both are structural since P-252: the handle of Sortable is `.adm-ord-grip` and nothing else, so the
     * name is not a handle only if the link is not inside the grip, and the grip does not open the client
     * only if the grip is not inside the link and holds nothing. A click is not simulated: markup is the proof.
     */
    public function test_the_link_is_not_inside_the_grip(): void
    {
        $xp = $this->xpath($this->viewPage($this->order()));

        $this->assertSame(1, $xp->query('//a[@data-client-link]')->length);
        $this->assertSame(0, $xp->query('//*[contains(@class,"adm-ord-grip")]//a[@data-client-link]')->length, 'the link is not in the handle');
        $this->assertSame(0, $xp->query('//a[@data-client-link]//*[@draggable or @data-order-card-grip]')->length);
        $this->assertSame(0, $xp->query('//a[@data-client-link][@draggable or contains(@class,"adm-ord-grip")]')->length, 'the link is not a handle itself');
    }

    public function test_the_grip_is_not_inside_the_link_and_holds_nothing(): void
    {
        $xp = $this->xpath($this->viewPage($this->order()));

        $this->assertSame(0, $xp->query('//a[@data-client-link]//*[contains(@class,"adm-ord-grip")]')->length, 'the handle is not in the link');
        $this->assertSame(0, $xp->query('//a[contains(@class,"adm-ord-grip")]')->length, 'the handle is not a link');
        $this->assertSame(0, $xp->query('//*[contains(@class,"adm-ord-grip")]//a')->length, 'the handle holds no link');
        $this->assertSame(0, $xp->query('//*[contains(@class,"adm-ord-grip")]//*')->length, 'the handle holds nothing at all');
    }
}
