<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Orders\Actions\LeaveOrderNote;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\RelationManagers\EventsRelationManager;
use App\Modules\Rental\Fleet\Overdue;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\ShopTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * P-237: storage is UTC, the point lives in Kyiv. The literal hours below are typed here on purpose: a test that
 * converted them with the same helper would pass whatever the helper did.
 */
class ShopTimeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        try {
            CarbonImmutable::setTestNow();
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_guard_the_application_zone_stays_utc_and_the_point_has_its_own(): void
    {
        $this->assertSame('UTC', config('app.timezone'), 'app.timezone also writes timestamps: changing it splits every column into two zones');
        $this->assertSame('UTC', date_default_timezone_get());
        $this->assertSame('Europe/Kyiv', config('shop.timezone'));
    }

    /** @return array<string, array{string, string}> */
    public static function boundaries(): array
    {
        return [
            'winter, before the point midnight (+2)' => ['2030-02-05 21:59:59', '2030-02-05'],
            'winter, the point midnight' => ['2030-02-05 22:00:00', '2030-02-06'],
            'winter, half past midnight at the point' => ['2030-02-05 22:30:00', '2030-02-06'],
            'summer, before the point midnight (+3)' => ['2030-07-05 20:59:59', '2030-07-05'],
            'summer, 00:30 at the point is 21:30 UTC of the day before' => ['2030-07-05 21:30:00', '2030-07-06'],
        ];
    }

    /** @dataProvider boundaries */
    #[DataProvider('boundaries')]
    public function test_today_is_the_day_at_the_point_on_both_sides_of_midnight(string $utc, string $expected): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($utc.' UTC'));

        $this->assertSame($expected, ShopTime::dateString());
        $this->assertSame($expected, Overdue::today());
        $this->assertSame($expected.' 00:00:00', ShopTime::today()->toDateTimeString());
        $this->assertContains($expected, Overdue::constrain(DB::table('occupancies'))->getBindings());
    }

    public function test_overdue_days_turn_over_at_the_point_midnight_not_at_greenwich(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2030-02-05 20:30:00 UTC'));
        $this->assertSame(0, Overdue::daysSince('2030-02-05'), '22:30 at the point: still the 5th');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2030-02-05 22:30:00 UTC'));
        $this->assertSame(1, Overdue::daysSince('2030-02-05'), '00:30 at the point is the 6th, 22:30 UTC of the 5th');
    }

    public function test_a_stored_moment_is_shown_at_the_point_in_winter_and_in_summer(): void
    {
        $this->assertSame('22.12.2018 12:07', ShopTime::format(CarbonImmutable::parse('2018-12-22 10:07:48')));
        $this->assertSame('01.07.2024 13:00', ShopTime::format(CarbonImmutable::parse('2024-07-01 10:00:00')));
        $this->assertSame('06.02.2030 00:30', ShopTime::format(CarbonImmutable::parse('2030-02-05 22:30:00')));
        $this->assertNull(ShopTime::format(null));
    }

    public function test_a_point_day_as_a_range_of_stored_moments(): void
    {
        [$from, $to] = ShopTime::dayBounds('2030-02-06', '2030-02-06');

        $this->assertSame('2030-02-05 22:00:00', $from->toDateTimeString());
        $this->assertSame('2030-02-06 21:59:59', $to->toDateTimeString());
    }

    public function test_the_order_card_over_http_shows_the_journal_and_the_date_at_the_point(): void
    {
        $client = DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $order = Order::create(['site' => 'prokat', 'customer_id' => $client, 'status' => OrderStatus::Returned, 'channel' => OrderChannel::Site, 'currency' => 'UAH', 'total_amount' => 100, 'discount_amount' => 0, 'shipping_amount' => 0, 'number' => 2001]);
        $order->forceFill(['created_at' => '2024-07-01 21:30:00'])->saveQuietly();
        OrderEvent::create(['order_id' => $order->id, 'type' => OrderEventType::Comment, 'occurred_at' => '2018-12-22 10:07:48', 'note' => 'x']);

        $html = preg_replace('/\s+/u', ' ', strip_tags($this->actingAs(User::factory()->fullAccess()->create())
            ->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent()));

        $this->assertStringContainsString('22.12.2018 12:07', $html, 'the journal row');
        $this->assertStringNotContainsString('22.12.2018 10:07', $html);
        $this->assertStringContainsString('02.07.2024 00:30', $html, '21:30 UTC of the 1st is 00:30 of the 2nd at the point');
    }

    public function test_the_journal_of_a_unit_shows_the_time_at_the_point(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
        $unit = FleetUnit::create(['catalogue_product_id' => $product->id, 'inventory_no' => 'A-1', 'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready]);
        FleetUnitEvent::create(['fleet_unit_id' => $unit->id, 'location_id' => $location->id, 'type' => FleetUnitEventType::Issued, 'occurred_at' => '2030-02-05 08:05:00', 'from_status' => FleetUnitStatus::Ready, 'to_status' => FleetUnitStatus::Ready]);

        $html = preg_replace('/\s+/u', ' ', strip_tags(Livewire::test(EventsRelationManager::class, ['ownerRecord' => $unit, 'pageClass' => EditFleetUnit::class])->html()));

        $this->assertStringContainsString('5 Feb 2030 10:05:00', $html);
        $this->assertStringNotContainsString('08:05:00', $html);
    }

    public function test_a_new_timestamp_is_written_in_utc(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2030-02-05 22:30:00 UTC'));
        $user = User::factory()->fullAccess()->create();
        $client = DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $order = Order::create(['site' => 'prokat', 'customer_id' => $client, 'status' => OrderStatus::Returned, 'channel' => OrderChannel::Site, 'currency' => 'UAH', 'total_amount' => 100, 'discount_amount' => 0, 'shipping_amount' => 0, 'number' => 2002]);

        (new LeaveOrderNote)($order, $user, 'нотатка');

        $this->assertSame('2030-02-05 22:30:00', DB::table('order_events')->where('order_id', $order->id)->value('occurred_at'), 'the event moment is stored in UTC, 00:30 at the point is not what is written');
        $this->assertSame('2030-02-05 22:30:00', DB::table('orders')->where('id', $order->id)->value('created_at'));
        $this->assertSame('2030-02-05 22:30:00', DB::table('clients')->where('id', $client)->value('created_at'));
    }

    /**
     * Nothing is left unconverted: a stored moment is shown through ShopTime (or a column with ->timezone()), and
     * "today" is read only from ShopTime. The search reads the code, so a place added tomorrow reddens by itself.
     */
    public function test_no_place_shows_a_raw_moment_or_reads_today_on_its_own(): void
    {
        $skip = ['Modules/Legacy/', 'Support/Docs/', 'Console/Commands/Docs', 'Modules/Rental/ShopTime.php', 'Etl/'];
        $finder = (new Finder)->files()->in([base_path('app'), base_path('resources/views')])->name('*.php');
        $bad = [];
        foreach ($finder as $file) {
            $path = str_replace(base_path().'/', '', $file->getPathname());
            foreach ($skip as $s) {
                if (str_contains($path, $s)) {
                    continue 2;
                }
            }
            $code = $file->getContents();
            $checks = [
                '/\b(now\(\)|today\(\)|Carbon(Immutable)?::(today|now)\(\))\s*->\s*(toDateString|startOfDay)\(/' => 'own "today"',
                '/(?<![>\w:])(?<!function )today\(\)/' => 'own "today"',
                '/Carbon(Immutable)?::today\(/' => 'own "today"',
                '/_at\??->format\(/' => 'raw stored moment',
                '/->dateTime\((?:(?!->timezone\().){0,120}$/m' => 'column without ->timezone()',
            ];
            foreach ($checks as $re => $what) {
                if (preg_match_all($re, $code, $m, PREG_OFFSET_CAPTURE)) {
                    foreach ($m[0] as [$text, $off]) {
                        $line = substr_count(substr($code, 0, $off), "\n") + 1;
                        $bad[] = "{$path}:{$line} {$what}";
                    }
                }
            }
        }

        $this->assertSame([], $bad);
    }
}
