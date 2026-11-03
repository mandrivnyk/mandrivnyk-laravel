<?php

namespace Tests\Browser;

use App\Enums\OrderItemColumn;
use App\Models\User;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Actions\ReturnDeposit;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\ShopTime;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-463: the SEAM between the two halves of an order. The tests of tests/Browser each hold ONE step of the client, and
 * tests/Feature/Orders/OrderChainWalkTest holds the manager's whole walk; nothing asked whether the order the client
 * made is the order the manager then opens. Here one story is told in one test:
 *
 *   a signed-in client, in a real Chrome: the product page, the calculator, the cart, the checkout, "send" - then his
 *   own cabinet; then the manager, in the same Chrome: opens the card of THAT order, takes it through confirmation, issue
 *   with a deposit, return, inspection and the deposit back, and opens the card again at the end.
 *
 * WHAT IS COMPARED is values, not presence: the name of the model, the two dates, the price and the deposit as the client
 * read them on the calculator, in the cart, on the confirmation step and in the cabinet, against what is stored and what the
 * manager's card prints. The number is a different case: the client is told NO number (the "done" page holds none, the
 * cabinet says "order without a number" for a provisional one, P-217/P-434), so the seam there is that he is told none while the
 * manager's card carries the stored provisional one - and that the order he sees in the cabinet is the very row the manager opens.
 *
 * WHERE THE BROWSER STOPS (decided for P-463): the storefront, the cabinet and ONE panel screen (the card of the order,
 * read at the start and at the end) run in Chrome. The manager's MOVES (status, issue, deposit, receive, inspect) are the
 * real actions called in the test process - the process that writes rows the application under the browser then reads
 * (see {@see DuskTestCase}). Why not clicks: each move in the panel is a modal and a Livewire round, and the moves have
 * their own tests (ClaimsReopeningTest presses a Filament action; OrderChainWalkTest holds the walk); what the seam needs
 * from the panel is what the manager SEES of the client's order, and that is the card. What this does NOT prove: that the
 * buttons of the moves work in a browser - it proves that the card the buttons stand on shows the client's order.
 *
 * One run writes `storage/browser/seam-*.txt`: every compared value with its source, for the report.
 */
class ClientToManagerSeamTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    private const NAME = 'Намет Шов';

    /** The name a used piece is sold under: the model's name and the suffix the storefront adds (P-447). */
    private const USED_NAME = 'Намет Шов (Б/У)';

    /** @var list<string> */
    private array $seam = [];

    private function shop(): array
    {
        $location = Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = $this->product('seam-tent', true, self::NAME);
        $product->update(['tracks_units' => true]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 3]);
        foreach ([1 => 100, 2 => 150, 3 => 300] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 9000, 'is_available' => true, 'sort' => 1]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3700, 'is_available' => true, 'sort' => 0]);
        $unit = FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => 'SEAM-1',
            'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);

        return [$product, $unit];
    }

    /** "1 850 грн" -> 1850: the page spells a sum with a space of some kind; the digits are the value. */
    private function digits(string $text): int
    {
        return (int) preg_replace('/\D/', '', $text);
    }

    /**
     * The cart and the confirmation print a term once-a-year (`14.03 — 17.03.2031`, ShopTime TERM_YEAR_ONCE): read it back
     * into two ISO dates, the year being the last one written.
     *
     * @return list<string>
     */
    private function termIn(string $text): array
    {
        preg_match_all('/(\d{2})\.(\d{2})(?:\.(\d{4}))?/', $text, $m, PREG_SET_ORDER);
        $year = end($m)[3] ?? '';

        return array_map(fn (array $d): string => ($d[3] ?? $year).'-'.$d[2].'-'.$d[1], $m);
    }

    /** @return list<string> every dd.mm.yyyy in the text, as Y-m-d */
    private function datesIn(string $text): array
    {
        preg_match_all('/(\d{2})\.(\d{2})\.(\d{4})/', $text, $m, PREG_SET_ORDER);

        return array_map(fn (array $d): string => "{$d[3]}-{$d[2]}-{$d[1]}", $m);
    }

    private function note(string $what, mixed $client, mixed $manager): void
    {
        $this->seam[] = sprintf('%-34s client: %-28s  manager/stored: %s', $what, json_encode($client, JSON_UNESCAPED_UNICODE), json_encode($manager, JSON_UNESCAPED_UNICODE));
    }

    private function save(string $name): void
    {
        @mkdir(storage_path('browser'), 0777, true);
        file_put_contents(storage_path("browser/seam-{$name}.txt"), implode("\n", $this->seam)."\n");
    }

    private function same(string $what, mixed $expected, mixed $actual, mixed $client = null): void
    {
        $this->note($what, $client ?? $expected, $actual);
        $this->assertSame($expected, $actual, $what);
    }

    /** The first row of the group's table, keyed by the head of its column. @return array<string, string> */
    private function cardRow(Browser $browser, string $group): array
    {
        $browser->waitFor("[data-group={$group}] table", 15);

        $js = <<<'JS'
            const table = document.querySelector('[data-group="__G__"] table');
            const heads = [...table.querySelectorAll('thead th')].map(h => h.textContent.replace(/\s+/g, ' ').trim());
            const cells = [...table.querySelector('tbody tr').children].map(c => c.textContent.replace(/\s+/g, ' ').trim());
            return Object.fromEntries(heads.map((h, i) => [h, cells[i]]));
        JS;

        return $browser->script(str_replace('__G__', $group, $js))[0];
    }

    private function signIn(Browser $browser, string $email): void
    {
        $browser->visit(self::ORIGIN.'/')->driver->manage()->deleteAllCookies();
        $browser->visit(self::ORIGIN.'/account/login/')
            ->type('#account-email', $email)->type('#account-password', 'long-enough-1')
            ->press('Увійти')->waitForText('Вітаємо, Орест!');
    }

    public function test_the_order_the_client_made_is_the_order_the_manager_opens_and_walks_to_the_deposit_back(): void
    {
        [$product, $unit] = $this->shop();
        $manager = User::factory()->fullAccess()->create(['name' => 'Марія Менеджер']);
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => 'seam@example.com', 'password' => 'long-enough-1']);
        $account->markEmailAsVerified();

        $this->browse(function (Browser $browser) use ($unit, $manager) {
            $this->viewport($browser, 1280, 1000);

            // ---- the client: the product page and the calculator. A Saturday and a Sunday are asked for (P-454): the page moves them. ----
            $this->signIn($browser, 'seam@example.com');
            $browser->visit(self::ORIGIN.'/product/seam-tent/')->assertPresent('[data-calculator]');
            $browser->script(<<<'JS'
                const form = document.querySelector('[data-calculator] form');
                form.elements.from.value = '2031-03-15';
                form.elements.to.value = '2031-03-16';
                form.elements.to.dispatchEvent(new Event('change', { bubbles: true }));
            JS);
            $browser->waitFor('[data-calculator-note]:not([hidden])', 10);
            $from = $browser->value('[data-calculator] input[name=from]');
            $to = $browser->value('[data-calculator] input[name=to]');
            $this->assertSame(['2031-03-14', '2031-03-17'], [$from, $to], 'the page moved the weekend to Friday and Monday (P-454)');
            // P-508 gave the badge its words («за 2 дні»), and this test read it as a bare number - it is a
            // browser test, so the build never said so. The digits are the days.
            $calcDays = $this->digits($browser->text('[data-calculator-days]'));
            $calcTotal = $this->digits($browser->text('[data-calculator-total]'));
            $browser->screenshot('seam-1-calculator');

            // ---- the cart ----
            $browser->addToTheCart()->visit(self::ORIGIN.'/cart/')->assertPresent('.cart__line');
            // P-493: five columns. The name, the billed days and the two dates all stand in the item's cell,
            // and the deposit is the strip under the table, for the whole cart.
            $cartName = trim($browser->text('.cart__name'));
            // P-618: the dates and the billed days live in the card's own strip now, not in a cell of facts.
            $cartDates = $this->termIn($browser->text('.cart__line .mc-dates'));
            $cartDays = (int) $browser->text('.cart__line .mc-days b');
            $cartTotal = $this->digits($browser->text('.cart__rent'));
            $cartDeposit = $this->digits($browser->text('.cart__strip .deposit__sum'));
            $browser->screenshot('seam-2-cart');

            // ---- the checkout: contacts, delivery, the confirmation step, send ----
            $browser->visit(self::ORIGIN.'/checkout/')
                ->type('#checkout-name', 'Орест Покупець')->type('#checkout-phone', '+38 (050) 123-45-67')
                ->pressClearOfTheBar('button[type=submit]')->waitForLocation('/checkout/delivery/')
                ->radio('method', 'pickup')->pressClearOfTheBar('button[type=submit]')->waitForLocation('/checkout/confirm/')
                ->assertPresent('.checkout__line');
            $confirmName = trim($browser->text('.checkout__name'));
            $confirmDates = $this->termIn($browser->text('.checkout__item .cart__facts'));
            $confirmTotal = $this->digits($browser->text('.checkout__line td:nth-child(4)'));
            $confirmDeposit = $this->digits($browser->text('.cart__strip .deposit__sum'));
            $browser->screenshot('seam-3-confirm');
            $browser->pressClearOfTheBar('.checkout__form button[type=submit]')->waitForLocation('/checkout/success/');
            $successText = $browser->text('.checkout__result');
            $browser->screenshot('seam-4-success');

            // ---- what was stored ----
            $order = Order::query()->where('channel', 'site')->latest('id')->firstOrFail();
            $item = OrderItem::query()->where('order_id', $order->id)->sole();
            $booking = RentalBooking::query()->where('order_id', $order->id)->sole();
            $this->same('rows: orders / items / bookings', [1, 1, 1], [Order::query()->count(), OrderItem::query()->count(), RentalBooking::query()->count()]);
            $this->same('status at the send', OrderStatus::Request, $order->status);
            $this->same('booking at the send', BookingStatus::Request, $booking->status);
            $this->same('kind of the item', OrderItemKind::Rental, $item->kind);

            // the name
            $this->same('name: cart', self::NAME, $cartName);
            $this->same('name: confirmation', self::NAME, $confirmName);
            $this->same('name: stored snapshot', self::NAME, $item->name_snapshot);
            // the dates
            $this->same('dates: calculator fields', [$from, $to], [$booking->date_from->toDateString(), $booking->date_to->toDateString()]);
            $this->same('dates: cart', [$from, $to], $cartDates);
            $this->same('dates: confirmation', [$from, $to], $confirmDates);
            // the price
            $this->same('billed days: calculator = cart = stored', [$calcDays, $cartDays], [(int) $booking->billed_days, (int) $booking->billed_days]);
            $this->same('price: calculator', $calcTotal, (int) round((float) $item->total_price), $calcTotal);
            $this->same('price: cart', $cartTotal, (int) round((float) $item->total_price));
            $this->same('price: confirmation', $confirmTotal, (int) round((float) $item->total_price));
            $this->same('price: order total', $calcTotal, (int) round((float) $order->total_amount), $calcTotal);
            $this->same('price: no copecks stored for the line', (float) $calcTotal, (float) $item->total_price);
            // the deposit
            $this->same('deposit: cart', $cartDeposit, (int) round((float) $booking->deposit_amount));
            $this->same('deposit: confirmation', $confirmDeposit, (int) round((float) $booking->deposit_amount));
            // the number
            $this->assertTrue(OrderNumber::isProvisional($order->number), 'a site order gets a provisional number (P-217)');
            $this->assertStringNotContainsString((string) $order->number, $successText, 'the done page names no number (P-342)');
            $this->note('number: done page', 'none', $order->number);

            // ---- the client's own cabinet: the same order, still no number ----
            $browser->visit(self::ORIGIN.'/account/')->assertSee('Ваші замовлення');
            $listed = $browser->elements('li.cabinet__order');
            $this->assertCount(1, $listed, 'the cabinet lists the one order');
            $this->assertStringContainsString('Замовлення без номера', $browser->text('li.cabinet__order'));
            $this->assertStringNotContainsString((string) $order->number, $browser->text('li.cabinet__order'));
            $browser->visit(self::ORIGIN."/account/orders/{$order->id}/")->assertPresent('.cabinet__line');
            $this->assertStringNotContainsString((string) $order->number, $browser->text('h1').$browser->driver->getTitle());
            $cabinetDates = $this->datesIn($browser->text('.cabinet__line-dates'));
            $cabinetTotal = $this->digits($browser->text('.cabinet__total strong'));
            $cabinetDeposit = $this->digits($browser->text('.cabinet__line-deposit'));
            $this->same('name: cabinet', self::NAME, trim(explode(' × ', $browser->text('.cabinet__line-name'))[0]));
            $this->same('dates: cabinet', [$from, $to], $cabinetDates);
            $this->same('price: cabinet total', $calcTotal, $cabinetTotal, $calcTotal);
            $this->same('deposit: cabinet', $cartDeposit, $cabinetDeposit);
            $browser->screenshot('seam-5-cabinet');

            // ---- the manager: the card of THAT order, as it stands ----
            $browser->loginAs($manager)->visit(OrderResource::getUrl('view', ['record' => $order]));
            $row = $this->cardRow($browser, 'rental');
            $heading = $browser->waitFor('[data-order-heading-status]', 15)->text('.adm-ord-heading');
            $browser->screenshot('seam-6-card-at-the-start');

            $this->assertStringContainsString((string) OrderCardPresenter::numberLabel($order->number, false), $heading, 'the card carries the stored (provisional) number');
            $this->note('number: manager card heading', 'none shown to client', $heading);
            $this->same('card status at the start', OrderCardPresenter::statusLabel(OrderStatus::Request), trim($browser->text('[data-order-heading-status]')));
            $this->assertStringContainsString(self::NAME, $row[OrderItemColumn::Name->title()], 'card: the name');
            $this->note('name: manager card', self::NAME, $row[OrderItemColumn::Name->title()]);
            $term = $row[OrderItemColumn::Term->title()];
            $this->assertStringStartsWith(ShopTime::span($from, $to), $term, 'card: the term is the dates the client chose');
            $this->note('dates: manager card', [$from, $to], $term);
            $this->same('price: manager card sum', $calcTotal, $this->digits($row[OrderItemColumn::Sum->title()]), $calcTotal);
            $this->same('deposit: manager card', $cartDeposit, $this->digits($row[OrderItemColumn::Deposit->title()]));
            $this->same('quantity: manager card', 1, $this->digits($row[OrderItemColumn::Quantity->title()]));

            // ---- the manager's moves: the real actions, each by the person ----
            $transition = new TransitionOrder;
            $transition($order, OrderStatus::Processing, $manager);
            $transition($order, OrderStatus::Verbal, $manager);
            $transition($order, OrderStatus::Paid, $manager);
            app(IssueUnit::class)($booking, $unit, $manager);
            $transition($order, OrderStatus::Issued, $manager);
            $deposit = app(TakeDeposit::class)($order, DepositKind::Cash, $manager, (float) $booking->deposit_amount);
            $this->same('deposit taken = the one the client saw', $cartDeposit, (int) round((float) $deposit->held_amount));
            app(ReceiveBooking::class)($booking, $manager);
            app(InspectUnit::class)($unit, FleetUnitStatus::Ready, $manager);
            app(ReturnDeposit::class)($deposit, $manager);
            $transition($order, OrderStatus::Returned, $manager);

            // ---- the manager's card at the end ----
            $browser->visit(OrderResource::getUrl('view', ['record' => $order]))->waitFor('[data-order-deposit-rows] table', 15);
            $this->same('card status at the end', OrderCardPresenter::statusLabel(OrderStatus::Returned), trim($browser->text('[data-order-heading-status]')));
            $depositRow = $browser->text('[data-order-deposit-rows] tbody tr');
            $this->assertStringContainsString($manager->name, $depositRow, 'the deposit row names who took it');
            $this->note('deposit row (end)', $cartDeposit, $depositRow);
            $journal = $browser->text('.adm-ord-journal');
            $browser->screenshot('seam-7-card-at-the-end');
            $this->assertStringContainsString($manager->name, $journal, 'the journal names the manager');
            $this->assertStringContainsString(OrderCardPresenter::SITE_ACTOR, $journal, 'and says the first event is the site\'s');
        });

        // ---- every event of the walk names a person; the ones that do not are exactly the client's ----
        $order = Order::query()->sole();
        $booking = RentalBooking::query()->sole();
        $this->assertSame(BookingStatus::Returned, $booking->fresh()->status);
        $this->assertSame(DepositStatus::Returned, Deposit::query()->sole()->status);

        $unnamed = DB::table('order_events')->where('order_id', $order->id)->whereNull('actor_id')->pluck('type')->all();
        $this->same('order events without a person (the client\'s)', [OrderEventType::Create->value], $unnamed);
        $manager = User::query()->where('name', 'Марія Менеджер')->sole();
        $this->assertSame([$manager->id], DB::table('order_events')->where('order_id', $order->id)->whereNotNull('actor_id')->pluck('actor_id')->unique()->values()->all());
        $this->same('order events by the manager', 7, DB::table('order_events')->where('order_id', $order->id)->whereNotNull('actor_id')->count());
        foreach (['rental_booking_events', 'fleet_unit_events'] as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), $table);
            $this->assertSame(0, DB::table($table)->whereNull('actor_id')->count(), "$table: an event without a person");
            $this->assertSame([$manager->id], DB::table($table)->pluck('actor_id')->unique()->values()->all(), $table);
        }
        $deposit = Deposit::query()->sole();
        $this->assertSame([$manager->id, $manager->id], [$deposit->held_by, $deposit->returned_by]);

        $this->save('rental');
    }

    public function test_a_used_piece_bought_on_the_site_reaches_the_manager_as_a_sale_with_no_booking(): void
    {
        [$product, $unit] = $this->shop();
        $manager = User::factory()->fullAccess()->create(['name' => 'Марія Менеджер']);

        $this->browse(function (Browser $browser) use ($manager) {
            $this->viewport($browser, 1280, 1000);
            $browser->visit(self::ORIGIN.'/')->driver->manage()->deleteAllCookies();

            // ---- the client: the button, the cart, the checkout ----
            $browser->visit(self::ORIGIN.'/product/seam-tent/')->waitFor('.sale-offers button');
            $browser->addToTheCart('.sale-offers button')->visit(self::ORIGIN.'/cart/')->assertPresent('.cart__sale-line');
            // P-614: the purchase row now names a price, a quantity and a sum of its own, so reading the WHOLE
            // row for «the price» reads all three run together («3700» + «1» + «3700»). The price cell is read
            // by itself, and the sum is checked beside it - which is the stronger statement anyway: for one
            // used piece the two must agree, because there is one of it.
            $cartRow = $browser->text('.cart__sale-line .cart__sale-price');
            $cartSum = $browser->text('.cart__sale-line .cart__sale-sum');
            $cartCount = trim($browser->text('.cart__sale-line .cart__one'));
            $cartName = trim($browser->text('.cart__sale-line .cart__name'));
            $browser->screenshot('seam-sale-1-cart');
            $browser->visit(self::ORIGIN.'/checkout/')
                ->type('#checkout-name', 'Покупець Б/в')->type('#checkout-phone', '+38 (050) 123-45-67')
                ->pressClearOfTheBar('button[type=submit]')->waitForLocation('/checkout/delivery/')
                ->radio('method', 'pickup')->pressClearOfTheBar('button[type=submit]')->waitForLocation('/checkout/confirm/')
                ->assertPresent('.checkout__sale-line');
            $confirmRow = $browser->text('.checkout__sale-line');
            $confirmName = trim($browser->text('.checkout__sale-line td:nth-child(1)'));
            $browser->pressClearOfTheBar('.checkout__form button[type=submit]')->waitForLocation('/checkout/success/');
            $successText = $browser->text('.checkout__result');

            // ---- what was stored: ONE sale line, NO booking ----
            $order = Order::query()->sole();
            $item = OrderItem::query()->where('order_id', $order->id)->sole();
            $this->same('kind of the only line', OrderItemKind::Sale, $item->kind);
            $this->same('bookings of the order', 0, RentalBooking::query()->where('order_id', $order->id)->count());
            $this->same('the line points at no booking', null, $item->rental_booking_id);
            $this->same('bookings in the whole base', 0, RentalBooking::query()->count());
            // The one place the two halves spell a name differently, and on purpose in the code: the client reads the model's name
            // under the heading of used pieces, the order stores it with " (Б/У)" (CreateOrder, P-447). Held here as it is.
            $this->same('name: cart', self::NAME, $cartName);
            $this->same('name: confirmation', self::NAME, $confirmName);
            $this->same('name: stored snapshot (suffix added by CreateOrder)', self::USED_NAME, $item->name_snapshot, self::NAME);
            $this->same('price: cart', 3700, $this->digits($cartRow));
            $this->same('sum: cart', 3700, $this->digits($cartSum));
            $this->same('quantity: cart (one piece is one piece, P-614)', '1', $cartCount);
            $this->same('price: confirmation', 3700, $this->digits(str_replace($confirmName, '', $confirmRow)));
            $this->same('price: stored line', 3700, (int) round((float) $item->total_price));
            $this->same('price: order total', 3700, (int) round((float) $order->total_amount));
            $this->assertTrue(OrderNumber::isProvisional($order->number));
            $this->assertStringNotContainsString((string) $order->number, $successText);
            $this->same('status at the send', OrderStatus::Request, $order->status);

            // ---- the manager's card: the sale group holds it, the rental group is empty ----
            $browser->loginAs($manager)->visit(OrderResource::getUrl('view', ['record' => $order]));
            $browser->waitFor('[data-group=sale] table', 15);
            $saleRow = $this->cardRow($browser, 'sale');
            $this->assertStringContainsString(self::USED_NAME, $saleRow[OrderItemColumn::Name->title()]);
            $this->note('name: manager card', self::USED_NAME, $saleRow[OrderItemColumn::Name->title()]);
            $this->same('price: manager card sum', 3700, $this->digits($saleRow[OrderItemColumn::Sum->title()]));
            $this->assertNotNull($browser->element('[data-group=rental][data-group-empty]'), 'the card says there are no rental lines');
            $this->assertStringContainsString('Позицій немає', $browser->text('[data-group=rental]'));
            $this->assertStringContainsString((string) OrderCardPresenter::numberLabel($order->number, false), $browser->text('.adm-ord-heading'));
            $browser->screenshot('seam-sale-2-card');

            // ---- the manager's moves: what exists for a sale is the order's own status ----
            $transition = new TransitionOrder;
            foreach ([OrderStatus::Processing, OrderStatus::Verbal, OrderStatus::Paid, OrderStatus::Issued] as $status) {
                $transition($order, $status, $manager);
            }
            try {
                app(TakeDeposit::class)($order, DepositKind::Cash, $manager, 1000.0);
                $this->fail('A deposit was taken on an order with nothing issued.');
            } catch (DepositRefused) {
                $this->same('deposit on a sale-only order', 0, DB::table('deposits')->count());
            }

            $browser->visit(OrderResource::getUrl('view', ['record' => $order]))->waitFor('[data-order-heading-status]', 15);
            $this->same('card status at the end', OrderCardPresenter::statusLabel(OrderStatus::Issued), trim($browser->text('[data-order-heading-status]')));
            $browser->screenshot('seam-sale-3-card-at-the-end');
        });

        $order = Order::query()->sole();
        $manager = User::query()->where('name', 'Марія Менеджер')->sole();
        $this->same('rental_booking_events', 0, DB::table('rental_booking_events')->count());
        $this->same('fleet_unit_events (the park is untouched, ADR 0010)', 0, DB::table('fleet_unit_events')->count());
        $this->same('occupancies', 0, DB::table('occupancies')->count());
        $this->same('lines kind=sale in the order', 1, OrderItem::query()->where('order_id', $order->id)->where('kind', 'sale')->count());
        // the events that name nobody are the client's (create, and the site's own remark about the park); every transition names the manager
        $this->same('transitions by the manager', 4, DB::table('order_events')->where('order_id', $order->id)->where('type', OrderEventType::Transition->value)->where('actor_id', $manager->id)->count());
        $this->same('transitions without a person', 0, DB::table('order_events')->where('order_id', $order->id)->where('type', OrderEventType::Transition->value)->whereNull('actor_id')->count());
        $this->same('events without a person (the client\'s)', [OrderEventType::Create->value, OrderEventType::Comment->value], DB::table('order_events')->where('order_id', $order->id)->whereNull('actor_id')->orderBy('id')->pluck('type')->all());

        $this->save('sale');
    }
}
