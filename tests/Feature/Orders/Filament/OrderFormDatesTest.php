<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Filament\OrderFormDates;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder as CreateOrderPage;
use App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder as EditOrderPage;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Pricing\PriceCalculator;
use App\Modules\Rental\Pricing\Tariff;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * docs/tasks/P-148-order-lines-dates.md: one pair of dates over the lines of an
 * order form, lines inheriting it, a switch for dates of their own.
 *
 * Expected prices come from `PriceCalculator` on a hand-built `Tariff`, never
 * typed in. What the manager types is compared with what lands in
 * `rental_bookings`, which is where the dates live.
 */
class OrderFormDatesTest extends TestCase
{
    use AssertsNotificationBody;
    use RefreshDatabase;

    private const TIERS = [1 => 500.40, 2 => 900.60, 3 => 1250.60, 4 => 1500, 5 => 1700];

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
    }

    private function product(string $slug): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => "Намет {$slug}"]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach (self::TIERS as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $product;
    }

    private function calc(int $days, int $qty = 1): float
    {
        return (new PriceCalculator)->total(new Tariff(self::TIERS, tierCount: 5, priceNext: 150), $days, $qty);
    }

    private function client(): Client
    {
        return Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);
    }

    /** @return array<string, array{date_from: string, date_to: string, total: float}> slug => stored booking facts */
    private function stored(Order $order): array
    {
        return RentalBooking::query()->where('order_id', $order->id)->orderBy('id')->get()
            ->mapWithKeys(fn (RentalBooking $b): array => [
                CatalogueProduct::find($b->catalogue_product_id)->slug => [
                    'date_from' => $b->date_from->toDateString(), 'date_to' => $b->date_to->toDateString(), 'total' => (float) $b->total_price,
                ],
            ])->all();
    }

    public function test_one_pair_over_the_lines_and_every_line_takes_it(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $c = $this->product('c');

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_id' => $this->client()->id,
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08',
                'items' => [
                    ['product_id' => $a->id, 'quantity' => 1],
                    ['product_id' => $b->id, 'quantity' => 2],
                    ['product_id' => $c->id, 'quantity' => 1],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $stored = $this->stored(Order::sole());
        $this->assertSame(['a', 'b', 'c'], array_keys($stored));
        foreach ($stored as $slug => $booking) {
            $this->assertSame('2030-02-05', $booking['date_from'], $slug);
            $this->assertSame('2030-02-08', $booking['date_to'], $slug);
        }
        $this->assertEqualsWithDelta($this->calc(3, 2), $stored['b']['total'], 0.00001);
    }

    public function test_the_stored_result_is_what_the_operation_stores_for_the_same_dates_typed_per_line(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $client = $this->client();

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_id' => $client->id,
                'shared_from' => '2030-03-01', 'shared_to' => '2030-03-09',
                'items' => [['product_id' => $a->id, 'quantity' => 3], ['product_id' => $b->id, 'quantity' => 1]],
            ])
            ->call('create')->assertHasNoFormErrors();
        $viaForm = Order::query()->orderByDesc('id')->first();

        $viaOperation = (new CreateOrder)($this->manager, $client->id, null, [
            ['product_id' => $a->id, 'date_from' => '2030-03-01', 'date_to' => '2030-03-09', 'quantity' => 3],
            ['product_id' => $b->id, 'date_from' => '2030-03-01', 'date_to' => '2030-03-09', 'quantity' => 1],
        ])->order;

        $this->assertNotSame($viaForm->id, $viaOperation->id);
        $this->assertSame($this->stored($viaOperation), $this->stored($viaForm));
        $this->assertSame((string) $viaOperation->total_amount, (string) $viaForm->total_amount);
    }

    public function test_the_first_line_opens_with_todays_pick_up_date_and_return_is_left_empty(): void
    {
        $page = Livewire::test(CreateOrderPage::class);

        $page->assertFormSet(['shared_from' => now('Europe/Kyiv')->toDateString(), 'shared_to' => null, 'individual_dates' => false]);
        $this->assertCount(1, $page->get('data.items'));
    }

    /**
     * P-262: "today" in the form is the shop's date, which differs from the UTC date for three hours of every day.
     * The clock is frozen on both sides of Kyiv midnight (EEST, UTC+3 on 2026-10-12); expected dates are literals,
     * so this fails at any hour of the real day if the form reads the UTC date.
     */
    public function test_the_pick_up_date_is_the_shop_date_on_both_sides_of_kyiv_midnight(): void
    {
        foreach (['2026-10-12 20:30:00 UTC' => '2026-10-12', '2026-10-12 21:30:00 UTC' => '2026-10-13'] as $utc => $expected) {
            $this->travelTo(CarbonImmutable::parse($utc));

            Livewire::test(CreateOrderPage::class)->assertFormSet(['shared_from' => $expected]);

            $html = $this->get(OrderResource::getUrl('create'))->assertOk()->getContent();
            $this->assertStringContainsString('"shared_from":"'.$expected.'"', html_entity_decode($html, ENT_QUOTES), "at {$utc}");
        }
    }

    public function test_return_date_is_required_and_not_before_pick_up(): void
    {
        $a = $this->product('a');
        $form = ['client_id' => $this->client()->id, 'items' => [['product_id' => $a->id, 'quantity' => 1]]];

        Livewire::test(CreateOrderPage::class)->fillForm($form)->call('create')->assertHasFormErrors(['shared_to' => 'required']);
        Livewire::test(CreateOrderPage::class)->fillForm([...$form, 'shared_from' => '2030-02-05', 'shared_to' => '2030-02-04'])
            ->call('create')->assertHasFormErrors(['shared_to']);
        $this->assertSame(0, Order::count());
    }

    public function test_a_second_line_added_on_the_screen_has_the_dates_of_the_first_without_typing(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $page = Livewire::test(CreateOrderPage::class)
            ->fillForm(['client_id' => $this->client()->id, 'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08']);
        $first = array_key_first($page->get('data.items'));

        $page->callFormComponentAction('items', 'add');
        $keys = array_keys($page->get('data.items'));
        $this->assertCount(2, $keys);
        $page->set("data.items.{$first}.product_id", $a->id)->set("data.items.{$keys[1]}.product_id", $b->id);
        $page->call('create')->assertHasNoFormErrors();

        $stored = $this->stored(Order::sole());
        $this->assertSame(['date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'total' => $this->calc(3)], $stored['a']);
        $this->assertSame($stored['a'], $stored['b']);
    }

    public function test_the_preview_of_a_second_line_is_priced_on_the_shared_dates(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');

        $page = Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-13',
                'items' => [['product_id' => $a->id, 'quantity' => 1], ['product_id' => $b->id, 'quantity' => 2]],
            ]);

        $page->assertSeeHtml('Оплачувані дні');
        $this->assertSame(2, substr_count($page->html(), 'Сума позиції'));
        $page->assertSee(number_format($this->calc(8, 2), 0, '.', ' '))
            ->assertSee(number_format($this->calc(8, 1) + $this->calc(8, 2), 0, '.', ' '));
    }

    public function test_the_switch_moves_the_dates_into_the_lines_and_back(): void
    {
        $a = $this->product('a');
        $page = Livewire::test(CreateOrderPage::class)
            ->fillForm(['shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $a->id, 'quantity' => 1]]]);
        $key = array_key_first($page->get('data.items'));

        $page->assertFormFieldVisible('shared_from')->assertFormFieldVisible('shared_to')
            ->assertFormFieldHidden("items.{$key}.date_from")->assertFormFieldHidden("items.{$key}.date_to");

        $page->set('data.individual_dates', true)
            ->assertFormFieldVisible("items.{$key}.date_from")->assertFormFieldVisible("items.{$key}.date_to")
            ->assertFormFieldHidden('shared_from')->assertFormFieldHidden('shared_to')
            ->assertSet("data.items.{$key}.date_from", '2030-02-05')
            ->assertSet("data.items.{$key}.date_to", '2030-02-08');

        $page->set('data.individual_dates', false)
            ->assertFormFieldVisible('shared_from')
            ->assertFormFieldHidden("items.{$key}.date_from");
    }

    public function test_individual_dates_are_stored_per_line(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $page = Livewire::test(CreateOrderPage::class)
            ->fillForm(['client_id' => $this->client()->id, 'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $a->id, 'quantity' => 1]]])
            ->set('data.individual_dates', true);
        $first = array_key_first($page->get('data.items'));

        $page->callFormComponentAction('items', 'add');
        $second = array_keys($page->get('data.items'))[1];
        $page->set("data.items.{$second}.product_id", $b->id)
            ->set("data.items.{$second}.date_from", '2030-04-01')->set("data.items.{$second}.date_to", '2030-04-10');
        $page->call('create')->assertHasNoFormErrors();

        $stored = $this->stored(Order::sole());
        $this->assertSame(['2030-02-05', '2030-02-08'], [$stored['a']['date_from'], $stored['a']['date_to']]);
        $this->assertSame(['2030-04-01', '2030-04-10'], [$stored['b']['date_from'], $stored['b']['date_to']]);
        $this->assertEqualsWithDelta($this->calc(9), $stored['b']['total'], 0.00001);
        $this->assertNotNull($first);
    }

    public function test_a_line_added_while_dates_are_individual_starts_from_the_first_lines_dates(): void
    {
        $a = $this->product('a');
        $page = Livewire::test(CreateOrderPage::class)
            ->fillForm(['shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $a->id, 'quantity' => 1]]])
            ->set('data.individual_dates', true);
        $first = array_key_first($page->get('data.items'));
        $page->set("data.items.{$first}.date_from", '2030-06-01')->set("data.items.{$first}.date_to", '2030-06-05');

        $page->callFormComponentAction('items', 'add');
        $second = array_keys($page->get('data.items'))[1];

        $page->assertSet("data.items.{$second}.date_from", '2030-06-01')->assertSet("data.items.{$second}.date_to", '2030-06-05');
    }

    public function test_dates_that_have_drifted_apart_are_not_lost_when_the_switch_is_turned_off(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $page = Livewire::test(CreateOrderPage::class)
            ->fillForm(['shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $a->id, 'quantity' => 1]]])
            ->set('data.individual_dates', true)
            ->callFormComponentAction('items', 'add');
        [$one, $two] = array_keys($page->get('data.items'));
        $page->set("data.items.{$two}.product_id", $b->id)->set("data.items.{$two}.date_from", '2030-04-01')->set("data.items.{$two}.date_to", '2030-04-10');

        $page->set('data.individual_dates', false);

        $page->assertSet('data.individual_dates', true)
            ->assertSet("data.items.{$one}.date_from", '2030-02-05')
            ->assertSet("data.items.{$two}.date_from", '2030-04-01')
            ->assertSet("data.items.{$two}.date_to", '2030-04-10')
            ->assertNotified('Дати позицій різні, спільних не вийде');
    }

    public function test_lines_that_agree_fold_into_the_shared_pair_when_the_switch_is_turned_off(): void
    {
        $a = $this->product('a');
        $page = Livewire::test(CreateOrderPage::class)
            ->fillForm(['shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $a->id, 'quantity' => 1]]])
            ->set('data.individual_dates', true);
        $key = array_key_first($page->get('data.items'));
        $page->set("data.items.{$key}.date_to", '2030-02-11');

        $page->set('data.individual_dates', false)
            ->assertSet('data.individual_dates', false)
            ->assertSet('data.shared_from', '2030-02-05')
            ->assertSet('data.shared_to', '2030-02-11');
    }

    public function test_the_create_screen_over_http_has_one_pair_above_the_lines_and_todays_date_in_it(): void
    {
        $html = $this->get(OrderResource::getUrl('create'))->assertOk()->getContent();

        // The lines' own date fields are not drawn in the shared mode: one pair on the page, above the lines.
        $this->assertSame(1, preg_match_all('/id="form\.shared_from"/', $html));
        $this->assertSame(1, preg_match_all('/id="form\.shared_to"/', $html));
        $this->assertSame(0, preg_match_all('/id="form\.items\.[^"]*date_(from|to)"/', $html));
        $this->assertLessThan(strpos($html, 'Позиції прокату'), strpos($html, 'id="form.shared_from"'));
        $this->assertStringContainsString('Різні строки для позицій', $html);
        $this->assertStringContainsString('"shared_from":"'.now('Europe/Kyiv')->toDateString().'"', html_entity_decode($html, ENT_QUOTES));
        $this->assertStringContainsString('"shared_to":null', html_entity_decode($html, ENT_QUOTES));
        $this->assertStringContainsString('adm-ord-lines', $html);
    }

    private const HINT = 'Оберіть товар і дати: тут зʼявиться ціна.';

    public function test_the_create_screen_over_http_shows_the_hint_in_the_one_empty_line(): void
    {
        $html = $this->get(OrderResource::getUrl('create'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, self::HINT));
    }

    public function test_the_hint_is_said_by_the_first_empty_line_only(): void
    {
        $empty = ['product_id' => null, 'quantity' => 1];
        $page = Livewire::test(CreateOrderPage::class)->fillForm(['items' => [$empty, $empty, $empty]]);

        $this->assertCount(3, $page->get('data.items'));
        $this->assertSame(1, substr_count($page->html(), self::HINT));
    }

    public function test_a_filled_line_shows_its_price_in_any_position_and_the_hint_stays_with_the_first_line(): void
    {
        $a = $this->product('a');
        $dates = ['shared_from' => '2030-02-05', 'shared_to' => '2030-02-08'];

        // first filled, second empty: two prices' worth of block is one, and no hint is needed in the first
        $page = Livewire::test(CreateOrderPage::class)->fillForm([...$dates, 'items' => [['product_id' => $a->id, 'quantity' => 1], ['product_id' => null, 'quantity' => 1]]]);
        $this->assertSame(1, substr_count($page->html(), 'Сума позиції'));
        $this->assertSame(0, substr_count($page->html(), self::HINT));

        // first empty, second filled: the hint is in the first, the price in the second
        $page = Livewire::test(CreateOrderPage::class)->fillForm([...$dates, 'items' => [['product_id' => null, 'quantity' => 1], ['product_id' => $a->id, 'quantity' => 1]]]);
        $this->assertSame(1, substr_count($page->html(), 'Сума позиції'));
        $this->assertSame(1, substr_count($page->html(), self::HINT));

        // third filled behind two empty lines: its price is shown, the hint still once
        $page = Livewire::test(CreateOrderPage::class)->fillForm([...$dates, 'items' => [['product_id' => null, 'quantity' => 1], ['product_id' => null, 'quantity' => 1], ['product_id' => $a->id, 'quantity' => 1]]]);
        $this->assertSame(1, substr_count($page->html(), 'Сума позиції'));
        $this->assertSame(1, substr_count($page->html(), self::HINT));
    }

    /**
     * P-154. The click handler is read off the element, not searched for in the
     * page: it has to sit on the `<input type="date">` itself (the one that has
     * `showPicker`), and Alpine has to be able to compile it. Alpine builds
     * `__self.result = <value>` unless the value starts with `if (`/`let`/`const`,
     * so a value starting with `try` is a SyntaxError and the handler never exists.
     *
     * @return list<array{string, string}> tag name, handler of each date input in the html
     */
    private function dateInputs(string $html): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $found = [];
        foreach ((new \DOMXPath($dom))->query('//*[@*[name()="x-on:click"]]') as $el) {
            if (str_contains($el->getAttribute('x-on:click'), 'showPicker')) {
                $found[] = [$el->nodeName.':'.$el->getAttribute('type'), $el->getAttribute('x-on:click')];
            }
        }

        return $found;
    }

    private function assertAlpineCanCompile(string $expression): void
    {
        $wrapped = (bool) preg_match('/^[\n\s]*if.*\(.*\)/', trim($expression)) || (bool) preg_match('/^(let|const)\s/', trim($expression));
        if (! $wrapped) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(try|for|while|switch|do|var|function|class|throw|return)\b|^\s*\{/', $expression, 'Alpine would compile this as `__self.result = '.$expression.'`, a SyntaxError');
        }
    }

    public function test_every_date_field_opens_its_calendar_from_a_handler_on_the_input_itself(): void
    {
        $html = $this->get(OrderResource::getUrl('create'))->assertOk()->getContent();

        $handlers = $this->dateInputs($html);
        $this->assertSame(['input:date', 'input:date'], array_column($handlers, 0), 'the showPicker handler must sit on the date inputs and nowhere else');
        foreach ($handlers as [, $expression]) {
            $this->assertSame(OrderFormDates::OPEN_ON_CLICK, $expression);
            $this->assertAlpineCanCompile($expression);
        }

        // The individual mode draws the lines' fields, and they open the same way.
        $a = $this->product('a');
        $page = Livewire::test(CreateOrderPage::class)
            ->fillForm(['items' => [['product_id' => $a->id, 'quantity' => 1]]])
            ->set('data.individual_dates', true);
        $handlers = $this->dateInputs($page->html());
        $this->assertSame(['input:date', 'input:date'], array_column($handlers, 0));
        foreach ($handlers as [, $expression]) {
            $this->assertSame(OrderFormDates::OPEN_ON_CLICK, $expression);
        }
    }

    public function test_the_click_handler_leaves_a_browser_without_show_picker_alone_and_does_not_swallow_errors(): void
    {
        $expression = OrderFormDates::OPEN_ON_CLICK;

        $this->assertAlpineCanCompile($expression);
        // A missing showPicker is checked for, so the old browser keeps its icon and raises nothing...
        $this->assertStringContainsString("typeof \$el.showPicker === 'function'", $expression);
        // ...and nothing else is caught: a TypeError on the wrong element has to reach the console.
        $this->assertStringNotContainsString('catch', $expression);
    }

    public function test_edit_opens_a_shared_order_with_the_switch_off_and_the_pair_filled(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $order = (new CreateOrder)($this->manager, $this->client()->id, null, [
            ['product_id' => $a->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1],
            ['product_id' => $b->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1],
        ])->order;

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->assertFormSet(['individual_dates' => false, 'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08']);
    }

    public function test_edit_opens_an_order_with_different_dates_in_individual_mode_and_saves_nothing_changed(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $order = (new CreateOrder)($this->manager, $this->client()->id, null, [
            ['product_id' => $a->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1],
            ['product_id' => $b->id, 'date_from' => '2030-04-01', 'date_to' => '2030-04-10', 'quantity' => 1],
        ])->order;
        $before = $this->stored($order);
        $events = OrderEvent::where('order_id', $order->id)->count();

        $page = Livewire::test(EditOrderPage::class, ['record' => $order->id])->assertFormSet(['individual_dates' => true]);
        $page->call('save')->assertHasNoFormErrors();

        $this->assertSame($before, $this->stored($order->fresh()));
        $this->assertSame($events, OrderEvent::where('order_id', $order->id)->count());
    }

    public function test_edit_with_shared_dates_moves_every_line(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $order = (new CreateOrder)($this->manager, $this->client()->id, null, [
            ['product_id' => $a->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1],
            ['product_id' => $b->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1],
        ])->order;

        Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->fillForm(['shared_to' => '2030-02-12'])
            ->call('save')->assertHasNoFormErrors();

        $stored = $this->stored($order->fresh());
        $this->assertSame('2030-02-12', $stored['a']['date_to']);
        $this->assertSame('2030-02-12', $stored['b']['date_to']);
        $this->assertEqualsWithDelta($this->calc(7), $stored['b']['total'], 0.00001);
    }

    /** P-211: the warning names how to get back to shared dates and the pairs that differ now. */
    public function test_the_warning_tells_how_to_get_back_to_shared_dates_and_names_the_pairs(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $page = Livewire::test(CreateOrderPage::class)
            ->fillForm(['shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $a->id, 'quantity' => 1]]])
            ->set('data.individual_dates', true)
            ->callFormComponentAction('items', 'add');
        [, $two] = array_keys($page->get('data.items'));
        $page->set("data.items.{$two}.product_id", $b->id)->set("data.items.{$two}.date_from", '2030-04-01')->set("data.items.{$two}.date_to", '2030-04-10');

        $page->set('data.individual_dates', false);

        $this->assertNotificationBody(
            'Дати позицій різні, спільних не вийде',
            'зробіть дати всіх позицій однаковими',
            '2030-04-01',
        );
    }
}
