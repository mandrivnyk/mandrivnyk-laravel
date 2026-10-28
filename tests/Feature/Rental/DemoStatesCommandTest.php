<?php

namespace Tests\Feature\Rental;

use App\Console\Commands\DevGuardedMigrateCommand;
use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\ReinstateUnit;
use App\Modules\Rental\Actions\TransitionUnit;
use App\Modules\Rental\Console\Commands\RentalDemoStatesCommand;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Exceptions\UnitNotIssuable;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * P-212: the command that puts the database into the states nine cards ask a person to look at.
 *
 * The proof that matters is a snapshot of EVERY table before the run and after the rollback, compared by
 * content (an md5 of every row, and CHECKSUM TABLE), not by counts. The fixture holds what the real database
 * holds in kind: imported ("legacy") order, booking and event that must stay byte for byte, one unit that is
 * already `recompleting` with its own servicing row, and units of two models.
 */
class DemoStatesCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private string $home = '';

    /** @var list<FleetUnit> */
    private array $units = [];

    private CatalogueProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-12 10:00:00');

        $location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->actor = User::forceCreate(['name' => 'Demo Manager', 'email' => 'demo-manager@example.test', 'password' => 'x', 'role' => UserRole::cases()[0]]);

        $this->product = $this->model('demo-tent', 'Намет demo');
        $other = $this->model('demo-other', 'Інший намет');
        foreach (range(1, 9) as $n) {
            $this->units[] = FleetUnit::create([
                'catalogue_product_id' => $this->product->id, 'inventory_no' => "D-$n", 'current_location_id' => $location->id,
                'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
            ]);
        }
        FleetUnit::create(['catalogue_product_id' => $other->id, 'inventory_no' => 'O-1', 'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01']);

        // Already in the park as the real one is: one unit recompleting, with its servicing row.
        app(TransitionUnit::class)($this->units[0], FleetUnitStatus::Recompleting, $this->actor, 'before the demo');

        // An imported order, its booking and its events: read-only history (ADR 0029).
        $created = app(CreateOrder::class)($this->actor, null, ['name' => 'Імпортований', 'phone' => '+38 (067) 111-22-33'], [
            ['product_id' => $other->id, 'date_from' => '2026-09-01', 'date_to' => '2026-09-03', 'quantity' => 1],
        ]);
        DB::table('orders')->where('id', $created->order->id)->update(['legacy_id' => 77001]);
        DB::table('rental_bookings')->where('order_id', $created->order->id)->update(['legacy_id' => 88001, 'status' => BookingStatus::Returned->value]);
    }

    protected function tearDown(): void
    {
        // The rollback of the test transaction goes to the default connection by name: give it back first.
        if ($this->home !== '') {
            config(['database.default' => $this->home]);
        }
        parent::tearDown();
    }

    private function model(string $slug, string $name): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => $name]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 2, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $product;
    }

    /** @return array<string, array{rows: string, checksum: string, count: int}> every table: md5 of its rows by content, CHECKSUM TABLE, count */
    private function snapshot(): array
    {
        $out = [];
        foreach (DB::select('select table_name as t from information_schema.tables where table_schema = database() and table_type = "BASE TABLE" order by table_name') as $row) {
            $t = $row->t;
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE))->sort()->values();
            $out[$t] = [
                'rows' => md5($rows->implode("\n")),
                'checksum' => (string) DB::select("checksum table `$t`")[0]->Checksum,
                'count' => $rows->count(),
            ];
        }

        return $out;
    }

    private function statuses(): array
    {
        return FleetUnit::query()->orderBy('id')->pluck('status', 'id')->map(fn ($s) => $s->value)->all();
    }

    private function apply(): PendingCommand
    {
        // The owner runs it later than the fixture was made: updated_at of the touched units must move, or restoring it proves nothing.
        $this->travelTo('2026-10-12 11:30:00');

        return $this->artisan('rental:demo-states', ['--apply' => true, '--actor' => $this->actor->email]);
    }

    public function test_without_the_flag_it_prints_the_plan_and_the_database_is_unchanged(): void
    {
        $before = $this->snapshot();

        $this->artisan('rental:demo-states')
            ->expectsOutputToContain('PLAN (nothing is written)')
            ->expectsOutputToContain('its own client, its own orders')
            ->expectsOutputToContain('P-195')
            ->expectsOutputToContain('Nothing was written')
            ->assertSuccessful();
        $this->artisan('rental:demo-states', ['--rollback' => true])->assertSuccessful();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_builds_every_state_through_the_actions_and_leaves_imported_rows_alone(): void
    {
        $legacy = $this->legacyRows();
        $this->apply()->assertSuccessful();

        $this->assertSame($legacy, $this->legacyRows(), 'imported order, booking and their events are byte for byte');
        $client = DB::table('clients')->where('name', 'like', 'Демо P-212%')->sole();
        $orders = DB::table('orders')->where('customer_id', $client->id)->pluck('id');
        $this->assertSame(9, $orders->count());
        $this->assertSame(0, DB::table('orders')->whereIn('id', $orders)->whereNotNull('legacy_id')->count());

        $this->assertSame(1, DB::table('fleet_units')->where('status', 'written_off')->count(), 'P-190');
        $this->assertSame(['cash' => 1, 'document' => 1, 'cash+returned' => 1], [
            'cash' => DB::table('deposits')->where('kind', 'cash')->where('status', 'held')->count(),
            'document' => DB::table('deposits')->where('kind', 'document')->where('status', 'held')->count(),
            'cash+returned' => DB::table('deposits')->where('kind', 'cash')->where('status', 'returned')->count(),
        ]);
        $this->assertSame(1, DB::table('rental_booking_price_changes')->where('reason', 'extension')->count(), 'P-176');
        $this->assertSame(1, DB::table('occupancies')->where('cause', 'transit_out')->whereNull('actual_to')->count(), 'P-195');
        $this->assertSame(1, DB::table('occupancies')->where('cause', 'transit_back')->whereNull('actual_to')->count(), 'P-195');
        $this->assertSame(2, DB::table('rental_bookings')->where('status', 'cancelled')->count(), 'P-186');
        $this->assertSame(['force_majeure', 'client'], DB::table('rental_bookings')->where('status', 'cancelled')->orderBy('id')->pluck('cancellation_kind')->all());
        $this->assertSame(1, DB::table('rental_booking_refunds')->count(), 'one part already returned: the second press is the P-186 case');
        $this->assertSame(['declined', null], DB::table('rental_booking_offers')->orderBy('id')->pluck('answer')->all(), 'P-187: one answered, one waiting');
        $this->assertSame(0, DB::table('order_events')->whereIn('order_id', $orders)->whereNull('actor_id')->count());
    }

    public function test_apply_then_rollback_gives_back_every_table_by_content_and_every_unit_status(): void
    {
        $before = $this->snapshot();
        $statusesBefore = $this->statuses();
        $this->assertContains('recompleting', $statusesBefore, 'the base state is not uniform, as the real one');

        $this->apply()->assertSuccessful();
        $this->assertNotSame($before, $this->snapshot(), 'the run really wrote');
        $this->assertNotSame($statusesBefore, $this->statuses());

        $mid = $this->snapshot();
        $this->artisan('rental:demo-states', ['--rollback' => true])->expectsOutputToContain('Removes 9 orders and 9 bookings')->expectsOutputToContain('unit D-2 (legacy_id -): status back to ready')->assertSuccessful();
        $this->assertSame($mid, $this->snapshot(), 'the rollback plan writes nothing');

        $this->artisan('rental:demo-states', ['--rollback' => true, '--apply' => true])->assertSuccessful();

        $after = $this->snapshot();
        foreach ($before as $table => $was) {
            $this->assertSame($was, $after[$table], "table $table differs after the rollback");
        }
        $this->assertSame($before, $after);
        $this->assertSame($statusesBefore, $this->statuses());
    }

    public function test_the_rollback_also_takes_back_what_the_owner_did_to_the_demo_units(): void
    {
        $before = $this->snapshot();
        $this->apply()->assertSuccessful();

        // P-190 as the owner will press it: the written-off unit returns to the park (event, status, servicing row).
        $written = FleetUnit::query()->where('status', 'written_off')->sole();
        app(ReinstateUnit::class)($written, $this->actor, 'owner looked');

        $this->artisan('rental:demo-states', ['--rollback' => true, '--apply' => true])->assertSuccessful();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_it_does_not_run_twice(): void
    {
        $this->apply()->assertSuccessful();
        $mid = $this->snapshot();

        $this->apply()->expectsOutputToContain('already exists')->assertFailed();

        $this->assertSame($mid, $this->snapshot());
    }

    public function test_it_takes_only_ready_units_that_are_not_out_and_stops_when_there_are_too_few(): void
    {
        foreach (array_slice($this->units, 1, 3) as $unit) {
            app(TransitionUnit::class)($unit, FleetUnitStatus::Repair, $this->actor);
        }
        $before = $this->snapshot();

        $this->apply()->expectsOutputToContain('No priced rentable model')->assertFailed();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_action_that_refuses_stops_the_run_by_name_and_nothing_stays_written(): void
    {
        $before = $this->snapshot();
        // The command resolves the action from the container; an action that refuses must stop it, not be walked around.
        $this->app->bind(IssueUnit::class, fn () => new class
        {
            public function __invoke(): never
            {
                throw UnitNotIssuable::make('D-X', 'refused for the test');
            }
        });

        $this->apply()
            ->expectsOutputToContain('Step "deposit cash: issue" was refused by its action')
            ->expectsOutputToContain('Everything written so far was taken back')
            ->assertFailed();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_needs_an_existing_actor(): void
    {
        $before = $this->snapshot();

        $this->artisan('rental:demo-states', ['--apply' => true, '--actor' => 'nobody@example.test'])->assertFailed();
        $this->artisan('rental:demo-states', ['--apply' => true])->assertFailed();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_nothing_starts_it_but_a_person(): void
    {
        foreach (app(Schedule::class)->events() as $event) {
            $this->assertStringNotContainsString('rental:demo-states', (string) $event->command);
        }
        $this->assertFalse(DB::table('clients')->where('name', 'like', 'Демо P-212%')->exists(), 'booting the application and the test base class wrote nothing');
    }

    /** P-218: point the default connection at a database of another name; nothing connects before the refusal. */
    private function standOn(string $database): void
    {
        $this->home = config('database.default');
        config(['database.connections.elsewhere' => array_merge(config('database.connections.'.config('database.default')), ['database' => $database]), 'database.default' => 'elsewhere']);
        DB::purge('elsewhere');
    }

    public function test_it_says_where_it_may_run_by_the_name_of_the_database(): void
    {
        $this->assertTrue(RentalDemoStatesCommand::mayRunOn('mandrivnyk_app'), 'dev: the owner runs it there by hand');
        $this->assertTrue(RentalDemoStatesCommand::mayRunOn('mandrivnyk_app_test'));
        $this->assertTrue(RentalDemoStatesCommand::mayRunOn('mandrivnyk_app_test_p218_test_3'));
        $this->assertFalse(RentalDemoStatesCommand::mayRunOn('mandrivnyk_app_prod'), 'dev is matched exactly, not by prefix');
        $this->assertFalse(RentalDemoStatesCommand::mayRunOn('mandrivnyk'));
        $this->assertFalse(RentalDemoStatesCommand::mayRunOn('prokat'));
        $this->assertFalse(RentalDemoStatesCommand::mayRunOn(''));
        $this->assertTrue(DevGuardedMigrateCommand::isGuarded('mandrivnyk_app'), 'the migrate guard is true for dev; this predicate is not its reuse');
    }

    public function test_it_refuses_to_write_on_a_database_it_does_not_belong_to_and_names_it(): void
    {
        $this->standOn('mandrivnyk_app_live');

        $this->artisan('rental:demo-states', ['--apply' => true, '--actor' => $this->actor->email])
            ->expectsOutputToContain('Відмова: на базі (mandrivnyk_app_live) демонстраційні дані не пишуться і не відкочуються.')
            ->assertFailed();
        $this->artisan('rental:demo-states')->expectsOutputToContain('mandrivnyk_app_live')->assertFailed();
    }

    public function test_it_refuses_to_roll_back_there_too_and_the_demo_stays_where_it_was_made(): void
    {
        $this->apply()->assertSuccessful();
        $built = $this->snapshot();

        $this->standOn('mandrivnyk_app_live');
        $this->artisan('rental:demo-states', ['--rollback' => true, '--apply' => true])
            ->expectsOutputToContain('Відмова: на базі (mandrivnyk_app_live)')
            ->assertFailed();

        config(['database.default' => $this->home]);
        $this->assertSame($built, $this->snapshot(), 'the refused rollback removed nothing');
    }

    public function test_there_is_no_flag_that_lifts_the_guard(): void
    {
        $options = array_keys($this->app->make(RentalDemoStatesCommand::class)->getDefinition()->getOptions());
        foreach (['force', 'no-guard', 'unsafe', 'yes'] as $flag) {
            $this->assertNotContains($flag, $options);
        }
    }

    /** @return array<string, string> */
    private function legacyRows(): array
    {
        $order = DB::table('orders')->where('legacy_id', 77001)->first();
        $booking = DB::table('rental_bookings')->where('legacy_id', 88001)->first();

        return [
            'order' => json_encode($order),
            'booking' => json_encode($booking),
            'order_events' => json_encode(DB::table('order_events')->where('order_id', $order->id)->orderBy('id')->get()),
            'client' => json_encode(DB::table('clients')->where('id', $order->customer_id)->first()),
        ];
    }
}
