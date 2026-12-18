<?php

namespace Tests\Feature\Journal;

use App\Access\Actions\CreateRole;
use App\Access\Journal\AccessEventsSource;
use App\Access\Journal\JournalFeed;
use App\Access\Journal\JournalRegistry;
use App\Access\Power;
use App\Access\PowerLayout;
use App\Filament\Pages\Journal;
use App\Filament\Resources\Roles\RoleResource;
use App\Models\User;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use ReflectionClass;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-280: the screen of all the journals. The data is invented. The proof is of the rules that carry the
 * card: who opens it (full access, and none of the eight powers), what is shown by default (the rows with
 * a known author, the rows carried in from legacy only on the switch), the steady order, the links that
 * survive a subject that is gone, and that a journal added to the registry becomes a tab with no change to
 * the screen.
 */
class JournalScreenTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private User $owner;

    /** @var list<string> */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        DB::table('users')->delete();
        $this->owner = User::factory()->fullAccess()->create(['name' => 'Власниця Олена']);
    }

    protected function tearDown(): void
    {
        JournalRegistry::fake(null);
        parent::tearDown();
    }

    /** One line in each of the seven journals, none of them from legacy; returns the order id. */
    private function seedSeven(string $at = '2030-03-01 10:00:00'): int
    {
        $orderId = $this->realOrderId();
        DB::table('orders')->where('id', $orderId)->update(['number' => 1700 + $orderId]);
        $client = DB::table('orders')->where('id', $orderId)->value('customer_id');
        $loc = DB::table('locations')->insertGetId(['code' => 'shop'.$orderId, 'name' => 'Магазин', 'role' => 'customer', 'address' => 'Буча', 'created_at' => now(), 'updated_at' => now()]);
        $product = DB::table('catalogue_products')->insertGetId(['slug' => 'tent'.$orderId, 'servicing_days' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $unit = DB::table('fleet_units')->insertGetId(['catalogue_product_id' => $product, 'inventory_no' => DB::table('fleet_units')->where('inventory_no', 'НМ-7')->exists() ? 'НМ-7-'.$orderId : 'НМ-7', 'current_location_id' => $loc, 'status' => 'ready', 'created_at' => now(), 'updated_at' => now()]);
        $booking = DB::table('rental_bookings')->insertGetId([
            'order_id' => $orderId, 'catalogue_product_id' => $product, 'quantity' => 1, 'date_from' => '2030-03-02', 'date_to' => '2030-03-03',
            'billed_days' => 1, 'is_weekend' => 0, 'unit_price' => 1, 'total_price' => 1, 'status' => 'issued',
            'pickup_location_id' => $loc, 'return_location_id' => $loc, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $actor = $this->owner->id;

        DB::table('order_events')->insert(['order_id' => $orderId, 'type' => 'comment', 'actor_id' => $actor, 'occurred_at' => $at, 'note' => 'Нотатка менеджера']);
        DB::table('rental_booking_events')->insert(['booking_id' => $booking, 'actor_id' => $actor, 'location_id' => $loc, 'from_status' => 'paid', 'to_status' => 'issued', 'occurred_at' => $at, 'note' => 'Видано']);
        DB::table('fleet_unit_events')->insert(['fleet_unit_id' => $unit, 'actor_id' => $actor, 'location_id' => $loc, 'type' => 'inspected', 'occurred_at' => $at, 'from_status' => 'ready', 'to_status' => 'repair', 'note' => 'тріщина']);
        DB::table('client_events')->insert(['client_id' => $client, 'actor_id' => $actor, 'order_id' => $orderId, 'field' => 'phone', 'old_value' => '111', 'new_value' => '222', 'occurred_at' => $at]);
        DB::table('catalogue_events')->insert(['subject' => 'product', 'subject_id' => $product, 'subject_label' => 'Намет', 'type' => 'updated', 'actor_id' => $actor, 'field' => 'deposit_amount', 'label' => 'Застава, грн', 'old_value' => '3700', 'new_value' => '4000', 'occurred_at' => $at]);
        DB::table('rental_shop_setting_events')->insert(['actor_id' => $actor, 'field' => 'phone', 'occurred_at' => $at, 'note' => 'Телефон: «1» → «2»']);
        DB::table('access_events')->insert(['actor_id' => $actor, 'user_id' => $actor, 'type' => 'granted', 'occurred_at' => $at, 'note' => 'Доступ надано: роль «Менеджер»']);
        $page = DB::table('static_pages')->insertGetId(['is_published' => 1, 'sort' => 1, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('static_page_events')->insert(['actor_id' => $actor, 'static_page_id' => $page, 'page_label' => 'Правила прокату', 'type' => 'edited', 'occurred_at' => $at, 'note' => 'Сторінку «Правила прокату» змінено — українська: вміст', 'created_at' => $at, 'updated_at' => $at]);
        DB::table('stock_sync_supplier_events')->insert(['actor_id' => $actor, 'profile_code' => 'tramp', 'type' => 'replaced', 'occurred_at' => $at, 'note' => 'Доступи профілю «tramp» замінено: пароль', 'created_at' => $at, 'updated_at' => $at]);

        return $orderId;
    }

    // ---- who opens it ----

    public function test_full_access_opens_it_by_address_and_sees_it_in_the_menu_under_the_setup_group(): void
    {
        $this->actingAs($this->owner);

        $this->get(Journal::getUrl())->assertOk()->assertSee('Журнал')->assertSee('Змінити чи видалити запис тут не можна');
        $menu = collect(filament()->getNavigation())->mapWithKeys(fn ($g) => [(string) $g->getLabel() => collect($g->getItems())->map->getLabel()->all()]);
        $this->assertContains('Журнал', $menu['Наладка']);
    }

    public function test_none_of_the_eight_powers_opens_it_alone_and_no_seven_of_them_do_either(): void
    {
        foreach (Power::cases() as $power) {
            $role = (new CreateRole)(null, 'Лише '.$power->value, [$power]);
            $user = User::factory()->staff()->create(['role' => $role->code]);

            $this->actingAs($user)->get(Journal::getUrl())->assertForbidden();
            $this->assertFalse(Journal::canAccess(), $power->value);
            $this->get('/admin')->assertDontSee('/admin/journal');
        }

        // Full access is every power held; seven of the eight is not it, whichever one is missing.
        foreach (Power::cases() as $missing) {
            $seven = (new CreateRole)(null, 'Без '.$missing->value, array_values(array_filter(Power::cases(), fn (Power $p) => $p !== $missing)));
            $this->actingAs(User::factory()->staff()->create(['role' => $seven->code]))->get(Journal::getUrl())->assertForbidden();
        }
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get(Journal::getUrl())->assertRedirect();
    }

    public function test_it_is_in_the_full_access_only_list_and_in_no_power(): void
    {
        $this->assertContains(Journal::class, PowerLayout::fullAccessOnly());
        $this->assertNull(PowerLayout::homeOf(Journal::class));
        $this->assertCount(8, PowerLayout::homes(), 'no ninth power was made for it');
        $this->assertTrue(PowerLayout::opensForFullAccess($this->owner, Journal::class));
    }

    // ---- the registry ----

    public function test_every_model_of_an_event_that_has_an_actor_is_in_the_registry(): void
    {
        $registered = array_map(fn ($source) => $source->model(), JournalRegistry::sources());
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! preg_match('#/(\w+Event)\.php$#', $file->getPathname()) || ! str_contains($file->getPathname(), 'Models') && ! str_contains($file->getPathname(), 'Access/AccessEvent.php')) {
                continue;
            }
            $class = 'App\\'.str_replace('/', '\\', substr($file->getPathname(), strlen(app_path()) + 1, -4));
            if (class_exists($class) && is_subclass_of($class, Model::class) && in_array('actor_id', (new $class)->getFillable(), true)) {
                $found[] = $class;
            }
        }

        $this->assertCount(9, $found, 'the seven journals of 2026-10-14, the supplier credentials (P-523) and the static pages (P-550)');
        $this->assertEqualsCanonicalizing($found, $registered, 'A journal with an actor that is not in JournalRegistry::classes() would never show on the screen.');
    }

    public function test_the_tabs_are_the_registry_and_all_nine_are_read(): void
    {
        $this->seedSeven();

        $page = Livewire::actingAs($this->owner)->test(Journal::class);

        $tabs = collect($page->instance()->tabs());
        $this->assertSame(array_map(fn ($s) => $s->key(), JournalRegistry::sources()), $tabs->pluck('key')->all());
        $this->assertSame(['orders', 'bookings', 'fleet', 'clients', 'catalogue', 'settings', 'suppliers', 'pages', 'access'], $tabs->pluck('key')->all());
        $this->assertSame(array_fill(0, 9, 1), $tabs->pluck('count')->all());
        $this->assertSame(9, $page->instance()->entries()->total(), 'the tab "Усе" is the sum of the journals');
    }

    public function test_a_journal_added_to_the_registry_is_a_tab_and_the_view_is_not_touched(): void
    {
        $this->seedSeven();
        $eighth = new class extends AccessEventsSource
        {
            public function key(): string
            {
                return 'eighth';
            }

            public function tab(): string
            {
                return 'Восьма вкладка';
            }
        };
        JournalRegistry::fake([...JournalRegistry::sources(), $eighth]);

        $page = Livewire::actingAs($this->owner)->test(Journal::class);

        $page->assertSee('Восьма вкладка');
        $this->assertCount(10, $page->instance()->tabs());
        $this->assertSame(1, $page->instance()->counts()['eighth']);
        $this->assertSame(10, $page->instance()->entries()->total());

        JournalRegistry::fake(array_slice(JournalRegistry::sources(), 0, 6));
        Livewire::actingAs($this->owner)->test(Journal::class)->assertDontSee('Восьма вкладка')->assertDontSee('Доступ надано');
    }

    // ---- default and the switch for legacy ----

    public function test_by_default_the_rows_from_legacy_are_hidden_and_the_switch_shows_them_with_the_number(): void
    {
        $order = $this->seedSeven();
        DB::table('order_events')->insert([
            ['order_id' => $order, 'type' => 'create', 'actor_id' => null, 'legacy_actor_id' => 5, 'occurred_at' => '2019-01-01 10:00:00', 'legacy_id' => 9001, 'note' => null],
            ['order_id' => $order, 'type' => 'pay', 'actor_id' => null, 'legacy_actor_id' => null, 'occurred_at' => '2019-01-02 10:00:00', 'legacy_id' => 9002, 'note' => null],
        ]);

        $page = Livewire::actingAs($this->owner)->test(Journal::class);
        $this->assertSame(9, $page->instance()->entries()->total());
        $this->assertSame(2, $page->instance()->hiddenImported());
        $page->assertSee('Приховано 2 записів, перенесених із легасі')->assertDontSee('невідомо: запис із легасі');

        $page->set('withImported', true);
        $this->assertSame(11, $page->instance()->entries()->total());
        $this->assertSame(0, $page->instance()->hiddenImported());
        $page->assertSee('невідомо: запис із легасі')->assertSee('Показати й перенесене з легасі');
    }

    public function test_our_own_event_without_a_person_is_not_hidden_as_legacy(): void
    {
        DB::table('access_events')->insert(['actor_id' => null, 'type' => 'revoked', 'occurred_at' => now(), 'note' => 'Доступ відкликано', 'user_id' => $this->owner->id]);

        $page = Livewire::actingAs($this->owner)->test(Journal::class);

        $this->assertSame(1, $page->instance()->entries()->total());
        $page->assertSee('з оболонки сервера');
    }

    // ---- order ----

    public function test_rows_of_one_minute_keep_a_steady_order_by_id_descending(): void
    {
        foreach (range(1, 6) as $i) {
            DB::table('access_events')->insert(['actor_id' => $this->owner->id, 'type' => 'granted', 'occurred_at' => '2030-05-05 12:00:00', 'note' => "рядок {$i}", 'user_id' => $this->owner->id]);
        }
        DB::table('access_events')->insert(['actor_id' => $this->owner->id, 'type' => 'granted', 'occurred_at' => '2030-05-05 12:01:00', 'note' => 'новіший', 'user_id' => $this->owner->id]);

        $texts = fn () => collect(Livewire::actingAs($this->owner)->test(Journal::class)->instance()->entries()->items())->pluck('text')->all();

        $first = $texts();
        $this->assertSame(['новіший', 'рядок 6', 'рядок 5', 'рядок 4', 'рядок 3', 'рядок 2', 'рядок 1'], $first);
        $this->assertSame($first, $texts(), 'a second opening gives the same order');
    }

    public function test_ids_of_two_journals_in_one_second_do_not_make_the_order_random(): void
    {
        $this->seedSeven('2030-03-01 10:00:00');

        $keys = fn () => collect((new JournalFeed(withImported: true))->page()->items())->map(fn ($e) => $e->source)->all();

        $this->assertSame($keys(), $keys());
        $rows = collect((new JournalFeed(withImported: true))->page()->items());
        $expected = $rows->sortBy([['id', 'desc'], ['source', 'asc']])->map(fn ($e) => $e->source.$e->id)->values()->all();
        $this->assertSame($expected, $rows->map(fn ($e) => $e->source.$e->id)->all(), 'same time: the id, newest first; same id: the key of the journal');
    }

    // ---- links ----

    public function test_each_journal_has_a_row_that_leads_to_its_subject(): void
    {
        $order = $this->seedSeven();
        StockSyncSupplier::create(['code' => 'tramp', 'name' => 'Профіль tramp', 'source_type' => 'url', 'source_url' => 'https://supplier.invalid/price']);
        $role = (new CreateRole)(null, 'Менеджер', [Power::Orders]);
        DB::table('access_events')->insert(['actor_id' => $this->owner->id, 'role_code' => $role->code, 'type' => 'role_created', 'occurred_at' => '2029-01-01 10:00:00', 'note' => 'Роль «Менеджер» створено']);

        $entries = collect((new JournalFeed(withImported: true))->page()->items())->keyBy(fn ($e) => $e->source.'|'.$e->subject);
        $urls = $entries->map->url;

        $this->assertSame(OrderResource::getUrl('view', ['record' => $order]), $urls->first(fn ($u, $k) => str_starts_with($k, 'orders|')));
        $this->assertSame(OrderResource::getUrl('view', ['record' => $order]), $urls->first(fn ($u, $k) => str_starts_with($k, 'bookings|')));
        $this->assertStringContainsString('/fleet-units/', (string) $urls->first(fn ($u, $k) => str_starts_with($k, 'fleet|')));
        $this->assertStringContainsString('/clients/', (string) $urls->first(fn ($u, $k) => str_starts_with($k, 'clients|')));
        $this->assertStringContainsString('/catalogue-products/', (string) $urls->first(fn ($u, $k) => str_starts_with($k, 'catalogue|')));
        $this->assertStringContainsString('/shop-settings', (string) $urls->first(fn ($u, $k) => str_starts_with($k, 'settings|')));
        $this->assertStringContainsString('/stock-sync-suppliers/', (string) $urls->first(fn ($u, $k) => str_starts_with($k, 'suppliers|')));
        $this->assertSame(RoleResource::getUrl('edit', ['record' => $role->code]), $urls['access|Роль «Менеджер»']);
        foreach ($urls as $key => $url) {
            $this->assertNotNull($url, $key);
        }
    }

    public function test_an_order_without_a_number_is_told_apart_by_its_client_not_by_its_internal_id(): void
    {
        $order = $this->seedSeven();
        $withNumber = collect((new JournalFeed)->page()->items())->firstWhere('source', 'orders')->subject;
        $this->assertMatchesRegularExpression('/^Замовлення .*'.(1700 + $order).'/u', $withNumber);

        DB::table('orders')->where('id', $order)->update(['number' => null]);
        $without = collect((new JournalFeed)->page()->items())->firstWhere('source', 'orders')->subject;

        $this->assertSame('Замовлення без номера · '.DB::table('clients')->value('name'), $without);
        $this->assertDoesNotMatchRegularExpression('/\b'.$order.'\b/', $without);
    }

    public function test_a_link_to_a_subject_that_is_gone_is_absent_and_the_row_still_shows(): void
    {
        $this->seedSeven();
        DB::table('catalogue_events')->insert(['subject' => 'product', 'subject_id' => 987654, 'subject_label' => 'Зниклий намет', 'type' => 'deleted', 'actor_id' => $this->owner->id, 'occurred_at' => '2031-01-01 10:00:00']);
        DB::table('catalogue_events')->insert(['subject' => 'category', 'subject_id' => 987655, 'subject_label' => 'Зникла категорія', 'type' => 'updated', 'actor_id' => $this->owner->id, 'field' => 'name', 'label' => 'Назва', 'old_value' => 'a', 'new_value' => 'b', 'occurred_at' => '2031-01-02 10:00:00']);
        DB::table('access_events')->insert(['actor_id' => $this->owner->id, 'role_code' => 'gone', 'type' => 'role_deleted', 'occurred_at' => '2031-01-03 10:00:00', 'note' => 'Роль «Зникла» видалено']);

        $page = Livewire::actingAs($this->owner)->test(Journal::class);
        $entries = collect($page->instance()->entries()->items());

        $this->assertSame(12, $entries->count());
        $this->assertNull($entries->firstWhere('subject', 'Товар Зниклий намет')->url);
        $this->assertNull($entries->firstWhere('subject', 'Категорія Зникла категорія (вже видалено)')->url);
        $this->assertNull($entries->firstWhere('subject', 'Роль «gone» (вже видалена)')->url);
        $page->assertSee('Товар Зниклий намет')->assertSee('Товар видалено');
    }

    public function test_the_page_renders_a_link_for_an_existing_subject_and_text_for_a_gone_one(): void
    {
        $this->seedSeven();
        DB::table('catalogue_events')->insert(['subject' => 'product', 'subject_id' => 987654, 'subject_label' => 'Зниклий намет', 'type' => 'deleted', 'actor_id' => $this->owner->id, 'occurred_at' => '2031-01-01 10:00:00']);

        $html = $this->actingAs($this->owner)->get(Journal::getUrl())->assertOk()->getContent();

        $this->assertSame(8, substr_count($html, 'data-journal-link'), 'eight journals with a subject that exists, one link each; the ninth row, of the product that is gone, is text');
        $this->assertStringContainsString('Товар Зниклий намет', $html);
    }

    // ---- sentences for the two journals with no note ----

    public function test_the_two_journals_without_a_note_column_still_say_their_sentence(): void
    {
        $this->seedSeven();

        $page = Livewire::actingAs($this->owner)->test(Journal::class);

        $page->assertSee('Застава, грн: «3700» → «4000»')->assertSee('Телефон: «111» → «222»');
        $this->assertFalse(Schema::hasColumn('catalogue_events', 'note'));
        $this->assertFalse(Schema::hasColumn('client_events', 'note'));
    }

    // ---- filters ----

    public function test_search_looks_in_the_text_of_each_journal_and_in_the_words_of_the_kind(): void
    {
        $this->seedSeven();

        $found = fn (string $q) => collect(Livewire::actingAs($this->owner)->test(Journal::class)->set('search', $q)->instance()->entries()->items())->pluck('source')->sort()->values()->all();

        $this->assertSame(['orders'], $found('Нотатка'));
        $this->assertSame(['catalogue'], $found('4000'), 'a value kept in a column that is not a note');
        $this->assertSame(['clients'], $found('222'));
        $this->assertSame(['fleet'], $found('тріщина'));
        $this->assertSame(['orders'], $found('Коментар'), 'the kind of an event has words, and a search finds them');
        $this->assertSame([], $found('нічого такого'));
        $this->assertSame([], $found('%'), 'a percent sign is a character, not a wildcard');
    }

    public function test_filters_by_actor_dates_and_kind(): void
    {
        $this->seedSeven('2030-03-01 10:00:00');
        $other = User::factory()->fullAccess()->create(['name' => 'Інший Іван']);
        DB::table('access_events')->insert(['actor_id' => $other->id, 'type' => 'revoked', 'occurred_at' => '2030-04-10 09:00:00', 'note' => 'Доступ відкликано', 'user_id' => $other->id]);

        $page = Livewire::actingAs($this->owner)->test(Journal::class);
        $this->assertSame(10, $page->instance()->entries()->total());

        $this->assertSame(1, $page->set('actor', (string) $other->id)->instance()->entries()->total());
        $page->set('actor', '');
        $this->assertSame(1, $page->set('from', '2030-04-01')->instance()->entries()->total());
        $this->assertSame(9, $page->set('from', '')->set('to', '2030-03-31')->instance()->entries()->total());
        $page->set('to', '');
        $this->assertSame(1, $page->set('kind', 'access:revoked')->instance()->entries()->total());
        $this->assertSame(1, $page->set('tab', 'orders')->instance()->entries()->total(), 'switching a tab clears the kind, which belonged to another journal');
        $this->assertSame('', $page->get('kind'));
    }

    public function test_a_tab_reads_one_journal_only(): void
    {
        $this->seedSeven();

        $page = Livewire::actingAs($this->owner)->test(Journal::class)->set('tab', 'fleet');

        $this->assertSame(['fleet'], collect($page->instance()->entries()->items())->pluck('source')->unique()->all());
        $page->assertSee('Одиниця НМ-7');
    }

    // ---- nothing here writes ----

    public function test_there_is_no_control_that_changes_anything(): void
    {
        $this->seedSeven();
        $page = Livewire::actingAs($this->owner)->test(Journal::class);
        $html = $page->html();

        preg_match_all('/wire:click="([^"]*)"/', $html, $m);
        foreach ($m[1] as $call) {
            $this->assertMatchesRegularExpression('/^(\$set\(\'tab\'|previousPage|nextPage|gotoPage|setPage)/', html_entity_decode($call), 'a click that is not a tab or a page: '.$call);
        }
        $this->assertSame([], $page->instance()->getCachedHeaderActions());
        $this->assertDoesNotMatchRegularExpression('/mountAction|wire:submit|<form|type="submit"|wire:confirm/', $html);
        $this->assertSame([], array_values(array_filter(
            (new ReflectionClass(Journal::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            fn ($method) => $method->getDeclaringClass()->getName() === Journal::class && preg_match('/^(save|create|update|delete|remove|clear|edit|store|destroy)/i', $method->getName()) && $method->getName() !== 'updated',
        )), 'the page has no public method that could be called from the browser to change a journal');

        $before = array_map(fn ($t) => DB::table($t)->count(), ['order_events', 'access_events', 'catalogue_events']);
        $page->set('search', 'x')->set('tab', 'orders')->set('withImported', true);
        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), ['order_events', 'access_events', 'catalogue_events']));
    }

    // ---- not all the rows at once ----

    public function test_a_page_is_cut_in_the_database_and_the_queries_do_not_grow_with_the_rows(): void
    {
        $this->seedSeven();
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($this->owner)->test(Journal::class);
            $log = DB::getQueryLog();
            $n = count($log);
            DB::disableQueryLog();
            $this->queries = array_map(fn ($q) => $q['query'], $log);

            return $n;
        };
        $count();
        $few = $count();
        $fewQueries = $this->queries;

        foreach (['2030-06-01', '2030-06-02', '2030-06-03', '2030-06-04'] as $day) {
            $this->seedSeven($day.' 10:00:00');
        }
        $many = $count();

        $page = Livewire::actingAs($this->owner)->test(Journal::class);
        $this->assertSame(JournalFeed::PER_PAGE, count($page->instance()->entries()->items()));
        $this->assertSame(45, $page->instance()->entries()->total(), '5 lines in each of 9 journals; the page holds 25');
        $this->assertSame($few, $many, "the same number of queries for 7 rows and for 127:\n".json_encode(array_count_values(array_map(fn ($q) => substr($q, 0, 90), $this->queries)), JSON_UNESCAPED_UNICODE));
    }
}
