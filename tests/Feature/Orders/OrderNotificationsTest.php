<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Orders\Actions\DeliveryCorrection;
use App\Modules\Orders\Actions\PlaceSiteRequest;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Messaging\Channel;
use App\Modules\Orders\Messaging\CustomerLetter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Messaging\MailChannel;
use App\Modules\Orders\Messaging\NoticeLedger;
use App\Modules\Orders\Messaging\Notice;
use App\Modules\Orders\Messaging\OrderMoment;
use App\Modules\Orders\Messaging\Recipient;
use App\Modules\Orders\Messaging\TelegramChannel;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderNotice;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Transport\LogTransport;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-376: a request from the site tells two people (the buyer by letter, the manager by Telegram), taking it in
 * hand tells the buyer, and what carries it is a seam of channels. Held here: who is told and in what language;
 * that the letter has no number and no word about the park; that the manager's message has the provisional
 * number in words; that a failing channel costs the request nothing and leaves a trace; that nothing leaves the
 * machine from development; and that a third channel is a class and a config line.
 */
class OrderNotificationsTest extends TestCase
{
    use CreatesRealOrder;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const TOKEN = 'p376-test-token-not-a-real-one';

    private const FROM = '2031-08-12';

    private const TO = '2031-08-15';

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'nt', 'name' => 'Nt', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $depot = Location::query()->firstOrFail();

        $product = $this->product('nt-tent', uk: 'Намет Тест', ru: 'Палатка Тест');
        $product->update(['fleet_capacity' => 5]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);

        // The tent is taken on the dates by 4 of its 5: a request for 3 meets it. The letter must still say nothing of it.
        RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $product->id,
            'quantity' => 4, 'date_from' => self::FROM, 'date_to' => self::TO,
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 3,
            'status' => BookingStatus::Paid, 'channel' => 'phone',
            'pickup_location_id' => $depot->id, 'return_location_id' => $depot->id,
        ]);

        config(['services.telegram.token' => self::TOKEN, 'services.telegram.chat_id' => '-100123']);
        Mail::fake();
        Http::preventStrayRequests();
        $this->telegramAnswers(Http::response(['ok' => true]));

        // P-376: the telling is deferred until after the response. The tests that call an action directly have no
        // response to wait for, so here it runs at once; the tests of WHEN it runs call withDefer() themselves.
        $this->withoutDefer();
    }

    private function telegramAnswers(mixed $answer): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => $answer]);
    }

    private function place(string $locale, string $name = 'Тест Покупець', ?string $email = 'buyer@example.test', int $quantity = 3, string $comment = ''): Order
    {
        app()->setLocale($locale);
        $created = (new PlaceSiteRequest)(
            ['name' => $name, 'phone' => '+38 (050) 123-45-67', 'email' => $email ?? ''],
            [['product_id' => DB::table('catalogue_products')->where('slug', 'nt-tent')->value('id'), 'date_from' => self::FROM, 'date_to' => self::TO, 'quantity' => $quantity]],
            new DeliveryCorrection(DeliveryMethod::NovaPoshtaBranch, 'Київ', 'Відділення 1', 'вул. Тестова, 1'),
            $comment === '' ? null : $comment,
        );

        return $created->order->fresh();
    }

    private function letters(): array
    {
        return Mail::sent(CustomerLetter::class)->all();
    }

    private function telegramRequests(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'api.telegram.org'))->map(fn ($pair) => $pair[0])->all();
    }

    public function test_a_request_from_the_site_makes_two_messages_on_each_of_three_requests(): void
    {
        $this->place('uk', 'Перший');
        $this->place('ru', 'Второй');
        $this->place('uk', 'Третій', quantity: 1);

        $this->assertCount(3, $this->letters(), 'one letter to the buyer per request');
        $this->assertCount(3, $this->telegramRequests(), 'one message to the manager per request');
    }

    public function test_the_letter_is_in_the_language_of_the_order_in_both_languages(): void
    {
        $uk = $this->place('uk');
        $ru = $this->place('ru');

        $this->assertSame('uk', $uk->locale);
        $this->assertSame('ru', $ru->locale);

        [$ukLetter, $ruLetter] = $this->letters();
        $this->assertSame('Ми отримали вашу заявку', $ukLetter->envelope()->subject);
        $this->assertSame('Мы получили вашу заявку', $ruLetter->envelope()->subject);
        $this->assertStringContainsString('Намет Тест', $ukLetter->render());
        $this->assertStringContainsString('Палатка Тест', $ruLetter->render());
        $this->assertStringContainsString('Менеджер зателефонує', $ukLetter->render());
        $this->assertStringContainsString('Менеджер позвонит', $ruLetter->render());
        $this->assertStringNotContainsString('Менеджер позвонит', $ukLetter->render());
        $this->assertStringNotContainsString('Менеджер зателефонує', $ruLetter->render());
        $this->assertTrue(Mail::sent(CustomerLetter::class, fn (CustomerLetter $m) => $m->locale === 'ru')->isNotEmpty(), 'the mailer is told the language too');
    }

    public function test_the_letter_has_no_number_of_the_order_not_even_the_provisional_one(): void
    {
        foreach (['uk', 'ru'] as $locale) {
            $order = $this->place($locale);
            $this->assertNotNull($order->number);
            $this->assertGreaterThanOrEqual(100000, $order->number);
        }

        $numbers = Order::query()->whereNotNull('locale')->pluck('number')->all();
        $this->assertCount(2, $numbers);
        foreach ($this->letters() as $letter) {
            $html = $letter->render();
            $found = 0;
            foreach ($numbers as $number) {
                $found += substr_count($html, (string) $number);
            }
            $this->assertSame(0, $found, 'occurrences of the number of an order in the letter');
            $this->assertSame(0, preg_match('/#\s*\d|\d{5,}|провізор|провизор/u', $html), 'no number-like string, no word about a provisional one');
        }
    }

    public function test_the_letter_says_nothing_of_the_park_even_when_the_request_meets_a_taken_model(): void
    {
        $order = $this->place('uk');
        $this->assertTrue(RentalBooking::query()->where('order_id', $order->id)->exists());
        $this->assertGreaterThan(0, $order->events()->where('type', 'comment')->count(), 'the manager did get a conclusion about the collision - the fixture does meet one');

        $this->place('ru');
        foreach ($this->letters() as $letter) {
            $this->assertSame([], self::parkWordsIn($letter->render()), 'a word about availability, alternatives or the park in the letter');
        }
    }

    public function test_the_detector_of_park_words_catches_what_it_is_for(): void
    {
        foreach ([
            'У нас залишилось дві палатки', 'Є в наявності', 'Немає в наявності', 'Вільно на ці дати',
            'Осталось две штуки', 'В наличии', 'Свободна на эти даты', 'Можемо запропонувати схожий намет', 'Могу предложить другую модель', 'Альтернатива', 'Доступно',
        ] as $sentence) {
            $this->assertNotSame([], self::parkWordsIn($sentence), $sentence);
        }
        $this->assertSame([], self::parkWordsIn('Менеджер зателефонує вам і надішле реквізити'));
    }

    /** @return list<string> */
    private static function parkWordsIn(string $text): array
    {
        preg_match_all('/нал[иі]чи|наявн|залишил|лишил|залиш|осталос|остал|свобод|вільн|вольн|доступн|альтернатив|схож|аналог|предлож|запропону|замін|замен|в запасі|в запасе/iu', $text, $m);

        return $m[0];
    }

    public function test_the_managers_message_has_the_number_and_the_word_provisional(): void
    {
        $order = $this->place('uk', comment: 'Після шостої');

        [$request] = $this->telegramRequests();
        $text = $request->data()['text'];
        $label = OrderCardPresenter::numberLabel($order->number, long: false);

        $this->assertSame((string) $order->number.' (провізорний)', $label, 'the one spelling of a provisional number, six digits (P-370)');
        $this->assertStringContainsString($label, $text);
        $this->assertSame(1, substr_count($text, 'провізорний'));
        $this->assertStringContainsString('Тест Покупець', $text);
        $this->assertStringContainsString('Після шостої', $text);
        $this->assertStringContainsString('Намет Тест', $text);
        $this->assertSame('-100123', $request->data()['chat_id']);
        $this->assertSame(0, preg_match('/#\d{7,}/', $text), 'the old nine-digit spelling is not written again');
    }

    public function test_a_buyer_without_an_address_gets_no_letter_and_the_manager_is_told_all_the_same(): void
    {
        $this->place('uk', email: null);

        $this->assertCount(0, $this->letters());
        $this->assertCount(1, $this->telegramRequests());
    }

    public function test_a_channel_that_throws_costs_the_request_nothing_and_leaves_a_trace_without_the_token(): void
    {
        $this->telegramAnswers(fn () => throw new ConnectionException('cURL error 28 for https://api.telegram.org/bot'.self::TOKEN.'/sendMessage'));
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context);
        });

        $order = $this->place('uk');

        $this->assertSame(OrderStatus::Request, $order->status, 'the request stands');
        $this->assertCount(1, $this->letters(), 'the other channel was not stopped by the failing one');
        $traces = $order->events()->where('type', 'comment')->whereNull('actor_id')->where('note', 'like', 'Не вдалося повідомити%')->pluck('note');
        $this->assertCount(1, $traces, 'the manager can find out from the order that he was not told');
        $this->assertStringContainsString('менеджерові (Telegram)', $traces[0]);
        $this->assertStringContainsString('ConnectionException', $traces[0]);
        $this->assertStringNotContainsString(self::TOKEN, $traces[0]);
        $this->assertNotSame([], $logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString(self::TOKEN, $line, 'the token is in no log line');
        }
    }

    public function test_a_telegram_that_answers_with_an_error_is_the_same_failure(): void
    {
        $this->telegramAnswers(Http::response(['ok' => false], 500));

        $order = $this->place('ru');

        $this->assertSame(OrderStatus::Request, $order->status);
        $this->assertSame(1, $order->events()->where('note', 'like', 'Не вдалося повідомити менеджерові%')->count());
    }

    public function test_a_mailer_that_throws_is_the_same_failure_and_telegram_is_still_told(): void
    {
        config(['orders.channels' => [ThrowingChannel::class, TelegramChannel::class]]);

        $order = $this->place('uk');

        $this->assertSame(OrderStatus::Request, $order->status);
        $this->assertCount(1, $this->telegramRequests());
        $this->assertSame(0, $order->events()->where('note', 'like', 'Не вдалося повідомити менеджерові%')->count());
        $this->assertSame(1, $order->events()->where('note', 'like', 'Не вдалося повідомити покупцеві (зламаний)%')->count());
    }

    public function test_on_development_nothing_leaves_the_machine(): void
    {
        // The settings of development: the log mailer and no Telegram token.
        config(['mail.default' => 'log', 'services.telegram.token' => '', 'services.telegram.chat_id' => '']);
        $real = new MailManager(app());
        Mail::swap($real);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message;
        });

        $order = $this->place('uk');

        $this->assertInstanceOf(LogTransport::class, $real->mailer()->getSymfonyTransport(), 'the mailer of development is the log, not a server');
        Http::assertNothingSent();
        $this->assertTrue(collect($logged)->contains(fn (string $m) => str_contains($m, 'Ми отримали вашу заявку')), 'the letter went to the log');
        $this->assertSame(OrderStatus::Request, $order->status);
        $this->assertSame(0, $order->events()->where('note', 'like', 'Не вдалося%')->count(), 'not configured is not a failure');
    }

    public function test_the_test_environment_itself_has_no_token_to_send_with(): void
    {
        $this->assertSame('', (string) env('TELEGRAM_BOT_TOKEN'));
        $this->assertSame('', (string) env('TELEGRAM_CHAT_ID'));
    }

    public function test_the_secrets_are_named_in_the_example_file_and_empty(): void
    {
        $example = file_get_contents(base_path('.env.example'));
        $this->assertMatchesRegularExpression('/^TELEGRAM_BOT_TOKEN=$/m', $example);
        $this->assertMatchesRegularExpression('/^TELEGRAM_CHAT_ID=$/m', $example);
        $this->assertStringContainsString("env('TELEGRAM_BOT_TOKEN')", file_get_contents(config_path('services.php')));
    }

    public function test_a_third_channel_is_one_class_and_one_config_line_and_the_sender_is_not_touched(): void
    {
        $source = file_get_contents(app_path('Modules/Orders/Messaging/OrderNotifier.php'));
        foreach ([MailChannel::class, TelegramChannel::class, 'MailChannel', 'TelegramChannel', 'Mail::', 'Http::'] as $name) {
            $this->assertStringNotContainsString($name, $source, 'the sender names no channel');
        }
        $before = md5($source);

        NothingChannel::$seen = [];
        config(['orders.channels' => [...config('orders.channels'), NothingChannel::class]]);

        $order = $this->place('uk');

        $this->assertSame($before, md5(file_get_contents(app_path('Modules/Orders/Messaging/OrderNotifier.php'))));
        $this->assertSame(['customer', 'manager'], array_map(fn (Notice $n) => $n->recipient->value, NothingChannel::$seen), 'it is handed the same notices the others are');
        $this->assertSame($order->id, NothingChannel::$seen[0]->order->id);
        $this->assertCount(1, $this->letters(), 'the other two work as before');
        $this->assertCount(1, $this->telegramRequests());
        $this->assertSame(0, $order->events()->where('note', 'like', 'Не вдалося%')->count());
    }

    public function test_taking_a_request_in_hand_tells_the_buyer_in_the_language_of_the_order_and_nobody_else(): void
    {
        $order = $this->place('ru');
        $telegramBefore = count($this->telegramRequests());
        $user = User::factory()->create();

        (new TransitionOrder)($order, OrderStatus::Processing, $user);

        $letters = $this->letters();
        $this->assertCount(2, $letters, 'the letter of the request, and the letter of taking it in hand');
        $this->assertSame('Вашу заявку взяли в работу', $letters[1]->envelope()->subject);
        $this->assertSame([], self::parkWordsIn($letters[1]->render()));
        $this->assertStringNotContainsString((string) $order->number, $letters[1]->render());
        $this->assertSame($telegramBefore, count($this->telegramRequests()), 'the manager is not told what he did himself');

        // Any other step tells nobody: legacy keeps those notifications off, and so do we.
        (new TransitionOrder)($order, OrderStatus::Verbal, $user);
        (new TransitionOrder)($order, OrderStatus::Processing, $user);
        $this->assertCount(2, $this->letters(), 'processing reached from verbal is not "taken in hand"');
    }

    public function test_the_whole_way_through_the_storefront_in_russian_is_told_in_russian(): void
    {
        $this->post($this->at('/ru/cart/add/'), ['product' => 'nt-tent', 'from' => self::FROM, 'to' => self::TO, 'quantity' => 1])->assertRedirect();
        $this->post($this->at('/ru/checkout/'), ['name' => 'Тест', 'phone' => '+38 (050) 123-45-67', 'email' => 'buyer@example.test'])->assertStatus(303);
        $this->post($this->at('/ru/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->post($this->at('/ru/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/ru/checkout/success/'));

        $order = Order::query()->where('channel', 'site')->latest('id')->firstOrFail();
        $this->assertSame('ru', $order->locale);
        $this->assertCount(1, $this->letters());
        $this->assertSame('Мы получили вашу заявку', $this->letters()[0]->envelope()->subject);
        $this->assertCount(1, $this->telegramRequests());
    }

    public function test_the_checkout_sends_nothing_before_the_response_and_both_messages_after_it(): void
    {
        $this->withDefer();
        $seenWhenTheResponseWasReady = null;
        Event::listen(RequestHandled::class, function (RequestHandled $e) use (&$seenWhenTheResponseWasReady) {
            if ($e->request->is('*checkout/confirm*')) {
                $seenWhenTheResponseWasReady = ['http' => Http::recorded()->count(), 'mail' => count(Mail::sent(CustomerLetter::class))];
            }
        });

        $this->post($this->at('/ru/cart/add/'), ['product' => 'nt-tent', 'from' => self::FROM, 'to' => self::TO, 'quantity' => 1])->assertRedirect();
        $this->post($this->at('/ru/checkout/'), ['name' => 'Тест', 'phone' => '+38 (050) 123-45-67', 'email' => 'buyer@example.test'])->assertStatus(303);
        $this->post($this->at('/ru/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->post($this->at('/ru/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/ru/checkout/success/'));

        $this->assertSame(['http' => 0, 'mail' => 0], $seenWhenTheResponseWasReady, 'when the response was ready nothing had been sent');
        $this->assertCount(1, $this->telegramRequests(), 'after the response the manager is told');
        $this->assertCount(1, $this->letters(), 'after the response the buyer is told');
    }

    public function test_taking_in_hand_sends_nothing_until_the_deferred_work_runs(): void
    {
        $order = $this->place('uk');
        $user = User::factory()->create();
        $this->assertCount(1, $this->letters());

        $this->withDefer();
        (new TransitionOrder)($order, OrderStatus::Processing, $user);
        $this->assertCount(1, $this->letters(), 'the transition is written, the letter is not yet sent');

        app(DeferredCallbackCollection::class)->invoke();
        $this->assertCount(2, $this->letters());
    }

    public function test_the_telling_survives_a_response_that_breaks_after_the_order_is_written(): void
    {
        $this->withDefer();
        $this->place('uk');
        $this->assertCount(0, $this->telegramRequests());

        // What the middleware does for a response of 500: only the callbacks marked always are run.
        app(DeferredCallbackCollection::class)->invokeWhen(fn ($callback) => $callback->always);

        $this->assertCount(1, $this->telegramRequests());
        $this->assertCount(1, $this->letters());
    }

    public function test_the_letter_of_taking_in_hand_survives_a_response_that_breaks_too(): void
    {
        $order = $this->place('uk');
        $user = User::factory()->create();
        $this->withDefer();
        (new TransitionOrder)($order, OrderStatus::Processing, $user);

        app(DeferredCallbackCollection::class)->invokeWhen(fn ($callback) => $callback->always);

        $this->assertCount(2, $this->letters());
    }

    public function test_the_channels_serve_only_their_own_recipient(): void
    {
        $order = $this->place('uk');
        $customer = new Notice(OrderMoment::Created, Recipient::Customer, $order, 'uk');
        $manager = new Notice(OrderMoment::Created, Recipient::Manager, $order, 'uk');

        $this->assertTrue((new MailChannel)->deliver($customer));
        $this->assertFalse((new MailChannel)->deliver($manager));
        $this->assertTrue((new TelegramChannel)->deliver($manager));
        $this->assertFalse((new TelegramChannel)->deliver($customer));
    }

    // ---- P-382: the state of telling is a fact, read by a query, and zero means zero ----

    private function stateOf(Order $order): array
    {
        return $order->notices()->orderBy('recipient')->pluck('state', 'recipient')->map(fn ($s) => $s->value)->all();
    }

    public function test_three_requests_are_told_apart_by_a_query_told_failed_and_not_tried(): void
    {
        $told = $this->place('uk', 'Доставлена');

        $this->telegramAnswers(fn () => throw new ConnectionException('down'));
        $failed = $this->place('uk', 'Зламана');

        $this->telegramAnswers(Http::response(['ok' => true]));
        $this->withDefer(); // the process dies before the deferred work: it is never invoked
        $abandoned = $this->place('uk', 'Обірвана');
        $this->withoutDefer();

        $this->assertSame(['customer' => 'handed', 'manager' => 'handed'], $this->stateOf($told));
        $this->assertSame(['customer' => 'handed', 'manager' => 'failed'], $this->stateOf($failed));
        $this->assertSame(['customer' => 'pending', 'manager' => 'pending'], $this->stateOf($abandoned));

        $this->assertSame([$failed->id], NoticeLedger::undeliveredOrders()->pluck('id')->all(), 'only the broken one is undelivered');
        $this->assertSame('ConnectionException', $failed->notices()->where('recipient', 'manager')->value('failure'));
        $this->assertSame('Telegram', $failed->notices()->where('recipient', 'manager')->value('channel'));
    }

    public function test_every_new_request_has_a_recorded_result_and_the_unrecorded_are_zero(): void
    {
        $this->place('uk', 'Один');
        $this->place('ru', 'Два', email: null);

        $this->assertSame(0, NoticeLedger::unrecordedOrders()->count(), 'orders without a recorded result');
        $this->assertSame(0, OrderNotice::query()->where('state', 'pending')->count());
        $this->assertSame(4, OrderNotice::query()->count(), 'two recipients each');
    }

    public function test_success_leaves_a_trace_and_failure_does_not_depend_on_the_words_of_a_comment(): void
    {
        $order = $this->place('uk');
        $this->assertSame(2, $order->notices()->where('state', 'handed')->count(), 'success is recorded too');

        // A human comment that happens to say the same words changes no number.
        $order->events()->create(['type' => 'comment', 'actor_id' => null, 'note' => 'Не вдалося повідомити менеджерові (Telegram)', 'occurred_at' => now()]);
        $this->assertSame(0, NoticeLedger::standing()['undelivered']);
    }

    public function test_the_failure_comment_of_the_journal_stays_beside_the_state(): void
    {
        $this->telegramAnswers(Http::response(['ok' => false], 500));
        $order = $this->place('uk');

        $this->assertSame(1, $order->events()->where('note', 'like', 'Не вдалося повідомити менеджерові%')->count());
        $this->assertSame(1, $order->notices()->where('state', 'failed')->count());
    }

    public function test_not_configured_is_unserved_and_counts_as_undelivered_for_the_manager_only(): void
    {
        config(['services.telegram.token' => '', 'services.telegram.chat_id' => '']);
        $order = $this->place('uk');

        $this->assertSame(['customer' => 'handed', 'manager' => 'unserved'], $this->stateOf($order));
        $this->assertSame(1, NoticeLedger::standing()['undelivered']);

        $noAddress = $this->place('uk', email: null);
        $this->assertSame('unserved', $noAddress->notices()->where('recipient', 'customer')->value('state')->value);
        $this->assertSame(2, NoticeLedger::standing()['undelivered'], 'one more, for the manager, not for the missing address');
    }

    public function test_the_standing_reads_zero_only_when_everything_has_a_result(): void
    {
        $this->assertSame('ok', NoticeLedger::standing()['reading'], 'nothing placed, nothing open');

        $this->place('uk');
        $this->assertSame(['undelivered' => 0, 'not_tried' => 0, 'being_sent' => 0, 'reading' => 'ok'], NoticeLedger::standing());
    }

    public function test_a_process_that_died_before_the_deferred_work_reads_unknown_never_zero(): void
    {
        $this->withDefer();
        $this->place('uk');
        $this->withoutDefer();

        $this->assertSame('unknown', NoticeLedger::standing()['reading'], 'a fresh promise is being sent, not told');
        $this->assertSame(1, NoticeLedger::standing()['being_sent']);

        $this->travel(NoticeLedger::GRACE_MINUTES + 1)->minutes();
        $standing = NoticeLedger::standing();
        $this->assertSame('unknown', $standing['reading']);
        $this->assertSame(1, $standing['not_tried']);
        $this->assertSame(0, $standing['undelivered'], 'not tried is not failed');
    }

    public function test_orders_from_before_p376_are_neither_failed_nor_unknown(): void
    {
        $old = [$this->realOrderId(), $this->realOrderId(), $this->realOrderId()]; // no locale, no rows: the 1 720 of dev

        $this->assertSame(0, OrderNotice::query()->whereIn('order_id', $old)->count());
        $this->assertSame(0, NoticeLedger::undeliveredOrders()->whereIn('id', $old)->count());
        $this->assertSame(0, NoticeLedger::unrecordedOrders()->whereIn('id', $old)->count());
        $this->assertSame('ok', NoticeLedger::standing()['reading']);
    }

    public function test_an_order_of_the_new_kind_with_no_row_at_all_is_unknown(): void
    {
        $id = $this->realOrderId();
        DB::table('orders')->where('id', $id)->update(['locale' => 'uk']);

        $this->assertSame(1, NoticeLedger::unrecordedOrders()->count());
        $this->assertSame('unknown', NoticeLedger::standing()['reading']);
    }

    public function test_taking_in_hand_is_promised_and_settled_too(): void
    {
        $order = $this->place('uk');
        $user = User::factory()->create();

        (new TransitionOrder)($order, OrderStatus::Processing, $user);

        $this->assertSame('handed', $order->notices()->where('moment', 'taken')->where('recipient', 'customer')->value('state')->value);
        $this->assertSame(0, NoticeLedger::unrecordedOrders()->count());
    }

    public function test_the_orders_screen_shows_the_number_over_a_real_request_in_all_three_readings(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $url = OrderResource::getUrl('index');

        $this->place('uk');
        $this->get($url)->assertOk()->assertSee('data-notices="ok"', false)->assertSee('Не повідомлено: 0');

        $this->telegramAnswers(fn () => throw new ConnectionException('down'));
        $this->place('uk', 'Зламана');
        $this->get($url)->assertOk()->assertSee('data-notices="undelivered"', false)->assertSee('Не повідомлено: 1.')->assertDontSee('Не повідомлено: 0');

        $this->withDefer();
        $this->place('uk', 'Обірвана');
        $this->withoutDefer();
        $this->travel(NoticeLedger::GRACE_MINUTES + 1)->minutes();
        $this->get($url)->assertOk()->assertSee('data-notices="unknown"', false)->assertSee('Невідомо: 1')->assertSee('не пробували: 1')->assertDontSee('Не повідомлено: 0');
    }
}

/** A channel that is broken: the order must not notice. */
final class ThrowingChannel implements Channel
{
    public function name(): string
    {
        return 'зламаний';
    }

    public function deliver(Notice $notice): bool
    {
        if ($notice->recipient === Recipient::Customer) {
            throw new RuntimeException('SMTP is down');
        }

        return false;
    }
}

/** The third channel of the card: SMS that does nothing. It only remembers what it was handed. */
final class NothingChannel implements Channel
{
    /** @var list<Notice> */
    public static array $seen = [];

    public function name(): string
    {
        return 'СМС-нічого';
    }

    public function deliver(Notice $notice): bool
    {
        self::$seen[] = $notice;

        return false;
    }
}
