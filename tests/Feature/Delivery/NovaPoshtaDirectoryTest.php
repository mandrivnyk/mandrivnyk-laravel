<?php

namespace Tests\Feature\Delivery;

use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\Models\NovaPoshtaLoad;
use App\Modules\Delivery\NovaPoshta\Directory;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Support\Delivery\FakeCarrier;
use Tests\TestCase;

/**
 * P-343: the directory of Nova Poshta for the checkout. What is held here, each by a test that goes red when the rule is broken:
 *
 * 1. The loader keys cities and branches by the carrier's `Ref`, filters as legacy does, and is idempotent.
 * 2. The key never leaves the one request that needs it: not in the output, not in the log, not in a message.
 * 3. A directory is OFFERED only while fresh (7 days); otherwise the checkout is the plain-text one of P-342 and the request goes through.
 * 4. A page never asks the carrier's server: nothing is sent while the delivery step and the two lists are answered, in every
 *    state of the directory, and the sources of the storefront do not reach for the network at all.
 * 5. A city and a branch picked by key land in the same three fields of the order, from the directory's own names.
 *
 * The carrier is never really asked: `Http::fake()` stands in for it, and `Http::preventStrayRequests()` fails any request nobody expected.
 */
class NovaPoshtaDirectoryTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const KEY = 'ZZ-NP-SECRET-KEY-343';

    private const KYIV = '8d5a980d-391c-11dd-90d9-001a92567626';

    private const LVIV = 'db5c88f5-391c-11dd-90d9-001a92567626';

    private const ODESA = 'db5c88d0-391c-11dd-90d9-001a92567626';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.nova_poshta.key' => self::KEY]);
        Http::preventStrayRequests();

        Location::create(['code' => 'np', 'name' => 'Np', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->product('np-bag');
        $product = \App\Modules\Rental\Models\CatalogueProduct::query()->where('slug', 'np-bag')->firstOrFail();
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** One warehouse row as the carrier gives it. */
    private function row(string $ref, string $cityRef, string $city, string $area, int $number, string $name, array $over = []): array
    {
        return $over + [
            'Ref' => $ref, 'CityRef' => $cityRef, 'CityDescription' => $city, 'SettlementAreaDescription' => $area, 'Number' => (string) $number,
            'Description' => $name, 'ShortAddress' => $city.', вул. Тестова, '.$number, 'CategoryOfWarehouse' => 'Branch', 'WarehouseStatus' => 'Working',
        ];
    }

    private function uuid(int $n): string
    {
        return sprintf('00000000-0000-0000-0000-%012d', $n);
    }

    /** @return list<array> three cities, two branches each, plus the rows that must be filtered out */
    private function feed(): array
    {
        return [
            $this->row($this->uuid(1), self::KYIV, 'Київ', 'Київська', 2, 'Відділення №2'),
            $this->row($this->uuid(2), self::KYIV, 'Київ', 'Київська', 1, 'Відділення №1'),
            $this->row($this->uuid(3), self::LVIV, 'Львів', 'Львівська', 5, 'Відділення №5'),
            $this->row($this->uuid(4), self::LVIV, 'Львів', 'Львівська', 6, 'Відділення №6'),
            $this->row($this->uuid(5), self::ODESA, 'Одеса', 'Одеська', 9, 'Відділення №9'),
            $this->row($this->uuid(6), self::ODESA, 'Одеса', 'Одеська', 10, 'Відділення №10'),
            // out: a postomat, a closed branch, a row with no city name, a row with a made-up key
            $this->row($this->uuid(7), self::KYIV, 'Київ', 'Київська', 3, 'Поштомат №3', ['CategoryOfWarehouse' => 'Postomat']),
            $this->row($this->uuid(8), self::KYIV, 'Київ', 'Київська', 4, 'Відділення №4', ['WarehouseStatus' => 'NotWorking']),
            $this->row($this->uuid(9), $this->uuid(900), '', '', 7, 'Відділення без міста'),
            $this->row('not-a-key', self::KYIV, 'Київ', 'Київська', 8, 'Відділення з поганим ключем'),
        ];
    }

    /** A fresh stand-in for the carrier: the first stub that matches wins, so a second `Http::fake` would not replace the first. */
    private function carrierAnswers(mixed $answer): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(['api.novaposhta.ua/*' => $answer]);
    }

    private function carrierSays(array $rows): void
    {
        $this->carrierAnswers(FakeCarrier::answering($rows));
    }

    private function carrierIsDown(): void
    {
        $this->carrierAnswers(fn () => throw new ConnectionException('the carrier is down'));
    }

    private function load(): int
    {
        return Artisan::call('nova-poshta:load');
    }

    private function loaded(): void
    {
        $this->carrierSays($this->feed());
        $this->assertSame(0, $this->load(), Artisan::output());
    }

    // 1. the loader

    public function test_the_load_keeps_cities_and_branches_by_the_carriers_key_and_filters_as_legacy_does(): void
    {
        $this->carrierSays($this->feed());

        $this->assertSame(0, $this->load());
        $output = Artisan::output();

        $this->assertSame(3, NovaPoshtaCity::count());
        $this->assertSame(6, NovaPoshtaBranch::count(), 'a postomat, a closed branch, a row with no city and a made-up key are out');
        $this->assertSame('Київ', NovaPoshtaCity::where('ref', self::KYIV)->value('name'));
        $this->assertSame(['Київ' => 2, 'Львів' => 2, 'Одеса' => 2], NovaPoshtaBranch::query()->join('nova_poshta_cities as c', 'c.ref', '=', 'nova_poshta_branches.city_ref')->selectRaw('c.name as city_name, count(*) as n')->groupBy('c.name')->pluck('n', 'city_name')->all());
        $this->assertStringContainsString('Loaded 3 cities and 6 branches', $output);

        $load = NovaPoshtaLoad::sole();
        $this->assertSame([3, 6], [$load->cities, $load->branches]);
        $this->assertNotNull($load->finished_at);
    }

    public function test_it_asks_for_the_cities_once_then_for_each_citys_warehouses_page_by_page_and_the_key_goes_in_the_body_only(): void
    {
        $page1 = array_map(fn (int $i): array => $this->row($this->uuid(1000 + $i), self::KYIV, 'Київ', 'Київська', $i, "Відділення №$i"), range(1, 500));
        $page2 = [$this->row($this->uuid(2000), self::LVIV, 'Львів', 'Львівська', 1, 'Відділення №1')];
        $this->carrierSays([...$page1, ...$page2]);

        $this->assertSame(0, $this->load(), Artisan::output());

        $this->assertSame([2, 501], [NovaPoshtaCity::count(), NovaPoshtaBranch::count()]);
        $calls = [];
        foreach (Http::recorded() as [$r]) {
            $calls[] = [$r['calledMethod'], $r['methodProperties']['CityRef'] ?? null, $r['methodProperties']['Page'] ?? null];
        }
        $this->assertSame([
            ['getCities', null, null],
            ['getWarehouses', self::KYIV, '1'], ['getWarehouses', self::KYIV, '2'],
            ['getWarehouses', self::LVIV, '1'],
        ], $calls, 'one getCities, then each city on its own, a full page asking for the next');
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://api.novaposhta.ua/v2.0/json/'
            && $r['modelName'] === 'Address' && $r['apiKey'] === self::KEY && ! str_contains($r->url(), self::KEY)
            && ($r['calledMethod'] !== 'getWarehouses' || ($r['methodProperties']['Limit'] === '500' && $r['methodProperties']['Language'] === 'UA')));
    }

    public function test_getwarehouses_is_never_asked_without_a_city(): void
    {
        $this->loaded();

        $calls = FakeCarrier::warehouseCalls();
        $this->assertCount(3, $calls, 'one city at a time: Kyiv, Lviv and Odesa; the city with no name is not asked at all');
        foreach ($calls as $call) {
            $ref = $call['methodProperties']['CityRef'] ?? '';
            $this->assertTrue(is_string($ref) && $ref !== '', 'every getWarehouses carries a CityRef');
        }
        $this->assertSame([self::KYIV, self::LVIV, self::ODESA], array_map(fn (Request $r): string => $r['methodProperties']['CityRef'], $calls));
    }

    public function test_the_city_comes_from_getcities_with_both_names_and_the_area(): void
    {
        $rows = [$this->row($this->uuid(1), self::KYIV, 'Київ', 'Київська', 1, 'Відділення №1', ['CityDescriptionRu' => 'Киев'])];
        // The branch rows say something else about the city; the city is what getCities says, and nothing else.
        $this->carrierAnswers(function (Request $r) use ($rows) {
            if ($r['calledMethod'] === 'getCities') {
                return Http::response(['success' => true, 'data' => [['Ref' => self::KYIV, 'Description' => 'Київ-Місто', 'DescriptionRu' => 'Киев-Город', 'AreaDescription' => 'Область-З-Міст']]]);
            }

            return Http::response(['success' => true, 'data' => $rows]);
        });

        $this->assertSame(0, $this->load(), Artisan::output());

        $city = NovaPoshtaCity::where('ref', self::KYIV)->sole();
        $this->assertSame(['Київ-Місто', 'Киев-Город', 'Область-З-Міст'], [$city->name, $city->name_ru, $city->area]);
    }

    public function test_a_failure_of_getcities_is_said_as_a_number_and_empties_nothing(): void
    {
        $this->loaded();
        $before = [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::sole()->finished_at->toDateTimeString()];
        $rest = FakeCarrier::answering($this->feed());

        foreach ([
            'bad answer' => fn (Request $r) => $r['calledMethod'] === 'getCities' ? Http::response('<html>bad gateway</html>', 502) : $rest($r),
            'transport' => fn (Request $r) => $r['calledMethod'] === 'getCities' ? throw new ConnectionException('timed out') : $rest($r),
            'no city at all' => fn (Request $r) => Http::response(['success' => true, 'data' => []]),
        ] as $case => $answer) {
            $this->carrierAnswers($answer);
            $this->assertSame(1, $this->load(), $case);
            $this->assertStringContainsString('Failed at getCities: 0 cities with a branch and 0 branches had been read; none of it was kept.', Artisan::output(), $case);
            $this->assertSame($before, [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::sole()->finished_at->toDateTimeString()], $case);
        }
    }

    public function test_a_city_that_does_not_answer_is_skipped_and_counted_and_keeps_its_old_rows_while_the_rest_is_refreshed(): void
    {
        CarbonImmutable::setTestNow('2026-10-01 10:00:00');
        $this->loaded();
        $first = NovaPoshtaLoad::sole();
        $this->assertSame(0, NovaPoshtaCity::where('load_id', '!=', $first->id)->count());

        CarbonImmutable::setTestNow('2026-10-03 10:00:00');
        $renamed = $this->feed();
        $renamed[0]['CityDescription'] = $renamed[1]['CityDescription'] = 'Київ-Нове';
        $fake = FakeCarrier::answering($renamed);
        $this->carrierAnswers(fn (Request $r) => ($r['methodProperties']['CityRef'] ?? null) === self::ODESA ? Http::response('<html>bad gateway</html>', 502) : $fake($r));

        $this->assertSame(1, $this->load(), 'even one skipped city is a non-zero exit');

        $out = Artisan::output();
        $this->assertStringContainsString('Loaded 2 cities and 4 branches', $out);
        $this->assertStringContainsString('1 cities did not answer and were skipped; their earlier rows stay. First: Одеса.', $out);
        $this->assertStringContainsString('Stale cities (rows older than the last load): 1, the oldest since 2026-10-01 10:00:00.', $out);
        $this->assertSame('Київ-Нове', NovaPoshtaCity::where('ref', self::KYIV)->value('name'), 'the others are refreshed');
        $this->assertSame(1, NovaPoshtaCity::where('ref', self::ODESA)->count(), 'the skipped city stays');
        $this->assertSame(2, NovaPoshtaBranch::where('city_ref', self::ODESA)->count(), 'with its branches');
        $this->assertSame($first->id, NovaPoshtaCity::where('ref', self::ODESA)->value('load_id'), 'under the older load');
        $stale = app(Directory::class)->staleCities();
        $this->assertSame([1, '2026-10-01 10:00:00'], [$stale['count'], $stale['since']->toDateTimeString()]);

        // The next run that gets the city through makes it current and the exit zero again.
        $this->loaded();
        $this->assertSame(0, app(Directory::class)->staleCities()['count']);
    }

    public function test_when_every_city_fails_nothing_is_changed_and_it_is_a_failure_of_the_load(): void
    {
        $this->loaded();
        $before = [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::count()];
        $fake = FakeCarrier::answering($this->feed());
        $this->carrierAnswers(fn (Request $r) => $r['calledMethod'] === 'getWarehouses' ? Http::response('<html>bad gateway</html>', 502) : $fake($r));

        $this->assertSame(1, $this->load());

        $this->assertSame($before, [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::count()]);
    }

    public function test_an_expired_key_in_the_middle_is_the_loads_failure_not_a_cities(): void
    {
        $this->loaded();
        $before = [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::count()];
        $fake = FakeCarrier::answering($this->feed());
        $this->carrierAnswers(fn (Request $r) => ($r['methodProperties']['CityRef'] ?? null) === self::LVIV ? Http::response(['success' => false, 'errors' => ['API key expired']]) : $fake($r));

        $this->assertSame(1, $this->load());

        $this->assertStringContainsString('The carrier says the key has expired.', Artisan::output());
        $this->assertSame($before, [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::count()]);
    }

    public function test_the_dry_run_asks_getcities_once_writes_nothing_and_says_the_numbers(): void
    {
        $this->carrierSays($this->feed());

        $this->assertSame(0, Artisan::call('nova-poshta:load', ['--dry-run' => true]));
        $out = Artisan::output();

        $this->assertStringContainsString('The carrier lists 3 cities (1 rows without a key or a name left out).', $out);
        $this->assertStringContainsString('A full load would make 4 calls at least', $out);
        $this->assertStringContainsString('and 91 at most (30 pages a city).', $out);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r): bool => $r['calledMethod'] === 'getCities');
        $this->assertSame([0, 0, 0], [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::count()]);
    }

    public function test_the_dry_run_without_a_key_asks_no_one_and_says_so_in_words(): void
    {
        config(['services.nova_poshta.key' => null]);
        $this->carrierIsDown();

        $this->assertSame(1, Artisan::call('nova-poshta:load', ['--dry-run' => true]));

        Http::assertNothingSent();
        $this->assertStringContainsString('The key of Nova Poshta is not set', Artisan::output());
    }

    public function test_the_first_run_prints_what_it_skipped_and_why(): void
    {
        $this->carrierSays($this->feed());
        $this->assertSame(0, $this->load());

        $out = Artisan::output();
        $this->assertStringContainsString('skipped, city without key or name: 1', $out);
        $this->assertStringContainsString('skipped, branch without key or name: 1', $out);
        $this->assertStringContainsString('skipped, city without working branch: 0', $out);
        $this->assertStringContainsString('Without a Russian name', $out);
    }

    public function test_a_second_load_changes_nothing_and_a_renamed_city_is_the_same_row(): void
    {
        $this->loaded();
        $ids = NovaPoshtaCity::orderBy('id')->pluck('id', 'ref')->all();

        $this->loaded();
        $this->assertSame($ids, NovaPoshtaCity::orderBy('id')->pluck('id', 'ref')->all(), 'a second load adds no row and moves no id');
        $this->assertSame([3, 6, 2], [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::count()]);

        $renamed = $this->feed();
        $renamed[0]['CityDescription'] = $renamed[1]['CityDescription'] = 'Київ-Нове';
        $this->carrierSays($renamed);
        $this->assertSame(0, $this->load());
        $this->assertSame('Київ-Нове', NovaPoshtaCity::where('ref', self::KYIV)->value('name'));
        $this->assertSame($ids[self::KYIV], NovaPoshtaCity::where('ref', self::KYIV)->value('id'), 'found by key, not by name');
    }

    public function test_what_the_carrier_no_longer_lists_is_removed_and_an_empty_answer_removes_nothing(): void
    {
        $this->loaded();

        $this->carrierSays(array_slice($this->feed(), 0, 4));
        $this->assertSame(0, $this->load());
        $this->assertSame([2, 4], [NovaPoshtaCity::count(), NovaPoshtaBranch::count()], 'Odesa and its branches left the carrier\'s list');

        $this->carrierSays([]);
        $this->assertSame(1, $this->load());
        $this->assertSame([2, 4, 2], [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::count()], 'an empty answer is a failure and the directory stays');
    }

    public function test_a_failed_load_leaves_the_directory_and_its_date_as_they_were(): void
    {
        $this->loaded();
        $before = [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::sole()->finished_at->toDateTimeString()];

        foreach ([
            Http::response(['success' => false, 'errors' => ['API key expired']]),
            Http::response('<html>bad gateway</html>', 502),
            Http::response(['success' => true]),
            fn () => throw new ConnectionException('cURL error 28: timed out'),
        ] as $answer) {
            $this->carrierAnswers($answer);
            $this->assertSame(1, $this->load());
        }

        $this->assertSame($before, [NovaPoshtaCity::count(), NovaPoshtaBranch::count(), NovaPoshtaLoad::sole()->finished_at->toDateTimeString()]);
    }

    public function test_without_a_key_nothing_is_asked_nothing_is_changed_and_it_fails(): void
    {
        $this->loaded();
        config(['services.nova_poshta.key' => null]);
        $this->carrierIsDown();

        $this->assertSame(1, $this->load());

        Http::assertNothingSent();
        $this->assertSame([3, 6], [NovaPoshtaCity::count(), NovaPoshtaBranch::count()]);
    }

    // 2. the key is a secret

    public function test_the_key_is_in_no_output_no_log_and_no_message_even_when_the_carrier_or_the_transport_repeat_it(): void
    {
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function (...$args) use (&$logged): void {
            $logged[] = json_encode($args, JSON_UNESCAPED_UNICODE);
        });
        $out = '';

        foreach ([
            fn () => throw new ConnectionException('cURL error 7 for '.self::KEY),
            Http::response(['success' => false, 'errors' => ['Invalid key '.self::KEY]], 200),
            Http::response(self::KEY, 500),
            Http::response(['success' => false, 'errors' => ['API key expired']]),
        ] as $answer) {
            $this->carrierAnswers($answer);
            $this->assertSame(1, $this->load());
            $out .= Artisan::output();
        }
        config(['services.nova_poshta.key' => null]);
        $this->load();
        $out .= Artisan::output();
        Artisan::call('nova-poshta:load', ['--status' => true]);
        $out .= Artisan::output();

        $this->assertNotSame('', $out);
        $this->assertCount(5, $logged, 'every failed load is logged once, by its reason');
        $this->assertStringNotContainsString(self::KEY, $out);
        $this->assertStringNotContainsString(self::KEY, implode("\n", $logged));
        $this->assertStringNotContainsString('ZZ-NP-SECRET', $out.implode($logged));
    }

    public function test_the_key_is_not_in_the_repository(): void
    {
        $key = (string) config('services.nova_poshta.key');
        $this->assertSame(self::KEY, $key);

        // Nothing in the source names a real key: the only place it is read is the config, from the environment.
        $files = Finder::create()->files()->in([app_path(), base_path('config'), base_path('routes'), resource_path(), base_path('database'), public_path('js')])
            ->name(['*.php', '*.js', '*.blade.php']);
        $reads = [];
        foreach ($files as $file) {
            if (preg_match('/nova_poshta\.key|NOVA_POSHTA_API_KEY/', $file->getContents()) === 1) {
                $reads[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }
        sort($reads);
        $this->assertSame(['app/Modules/Delivery/NovaPoshta/LoadFailed.php', 'app/Modules/Delivery/NovaPoshta/Loader.php', 'config/services.php'], $reads, 'the key is read by the loader, from the config (LoadFailed only names it in a message), and by no one else');
    }

    // 3. freshness

    public function test_a_directory_is_offered_for_seven_days_after_its_last_load_and_not_after(): void
    {
        $directory = app(Directory::class);
        $this->assertSame('none', $directory->state());
        $this->assertFalse($directory->isUsable());

        CarbonImmutable::setTestNow('2031-03-01 10:00:00');
        $this->loaded();
        $this->assertSame(7, $directory->freshDays());

        foreach ([['2031-03-01 10:00:00', 'fresh'], ['2031-03-08 09:59:59', 'fresh'], ['2031-03-08 10:00:01', 'stale'], ['2031-04-01 10:00:00', 'stale']] as [$now, $state]) {
            CarbonImmutable::setTestNow($now);
            $this->assertSame($state, $directory->state(), $now);
            $this->assertSame($state === 'fresh', $directory->isUsable(), $now);
        }
        $this->assertSame(6, NovaPoshtaBranch::count(), 'a stale directory is kept, it is only not offered');

        Artisan::call('nova-poshta:load', ['--status' => true]);
        $this->assertStringContainsString('State: stale', Artisan::output());

        CarbonImmutable::setTestNow('2031-04-01 10:00:00');
        $this->loaded();
        $this->assertSame('fresh', $directory->state(), 'the next successful load makes it fresh again, with no other step');
    }

    public function test_the_status_command_fails_unless_the_directory_is_fresh(): void
    {
        $this->assertSame(1, Artisan::call('nova-poshta:load', ['--status' => true]));
        $this->assertStringContainsString('State: none', Artisan::output());

        $this->loaded();
        $this->assertSame(0, Artisan::call('nova-poshta:load', ['--status' => true]));
        $this->assertStringContainsString('3 cities, 6 branches', Artisan::output());
        Http::assertSentCount(4);
    }

    // 3 and 4. the checkout without a directory

    private function walkToDelivery(string $prefix = ''): void
    {
        $this->flushSession();
        $this->post($this->at($prefix.'/cart/add/'), ['product' => 'np-bag', 'from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => 1])->assertRedirect();
        $this->post($this->at($prefix.'/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
    }

    private function place(array $delivery): Order
    {
        $this->walkToDelivery();
        $this->post($this->at('/checkout/delivery/'), $delivery)->assertStatus(303)->assertRedirect($this->at('/checkout/confirm/'));
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));

        return Order::query()->where('channel', 'site')->latest('id')->firstOrFail();
    }

    private function deliveryPage(): TestResponse
    {
        return $this->get($this->at('/checkout/delivery/'))->assertOk();
    }

    public function test_with_an_empty_directory_the_fields_are_plain_text_and_the_order_goes_through(): void
    {
        $this->walkToDelivery();
        $page = $this->deliveryPage();
        foreach (['data-np-cities', 'city_ref', 'branch_ref', 'np-cities', 'checkout-delivery.js'] as $offered) {
            $page->assertDontSee($offered, false);
        }
        $page->assertSee('name="city"', false)->assertSee('name="branch_name"', false);

        $order = $this->place(['method' => 'nova_poshta', 'city' => 'Чернівці', 'branch_name' => 'Відділення 7', 'branch_address' => '']);

        $this->assertSame(DeliveryMethod::NovaPoshtaBranch, $order->delivery_method);
        $this->assertSame(['Чернівці', 'Відділення 7'], [$order->delivery_city, $order->delivery_branch_name]);
        Http::assertNothingSent();
    }

    public function test_with_a_stale_directory_the_page_is_plain_text_again_and_a_made_up_pick_changes_nothing(): void
    {
        CarbonImmutable::setTestNow('2031-03-01 10:00:00');
        $this->loaded();
        CarbonImmutable::setTestNow('2031-03-20 10:00:00');
        $this->walkToDelivery();
        $this->deliveryPage()->assertDontSee('data-np-cities', false)->assertDontSee('city_ref', false);

        $order = $this->place(['method' => 'nova_poshta', 'city' => 'Мій текст', 'branch_name' => 'Мій текст відділення', 'city_ref' => self::KYIV, 'branch_ref' => $this->uuid(1)]);

        $this->assertSame(['Мій текст', 'Мій текст відділення'], [$order->delivery_city, $order->delivery_branch_name], 'a stale directory picks nothing, whatever the form sends');
        $this->assertSame([], app(Directory::class)->cities('Ки'));
        $this->assertSame([], app(Directory::class)->branches(self::KYIV));
    }

    public function test_the_pages_and_the_lists_never_ask_the_carrier_in_any_state_of_the_directory(): void
    {
        $asked = 0;

        foreach (['none', 'fresh', 'stale'] as $state) {
            if ($state !== 'none') {
                CarbonImmutable::setTestNow('2031-03-01 10:00:00');
                $this->carrierSays($this->feed());
                $this->load();
            }
            CarbonImmutable::setTestNow($state === 'stale' ? '2031-04-01 10:00:00' : '2031-03-01 11:00:00');
            $this->carrierIsDown();

            foreach (['', '/ru'] as $prefix) {
                $this->walkToDelivery($prefix);
                $this->get($this->at($prefix.'/checkout/delivery/'))->assertOk()->assertSee('name="method"', false);
                $asked++;
            }
            $this->get($this->at('/nova-poshta/cities/?q=Ки'))->assertOk();
            $this->get($this->at('/nova-poshta/branches/?city='.self::KYIV))->assertOk();
            $this->post($this->at('/checkout/delivery/'), ['method' => 'nova_poshta', 'city' => 'Київ', 'branch_name' => 'Відділення №1', 'city_ref' => self::KYIV])->assertStatus(303);
            $asked += 3;

            Http::assertNothingSent();
        }

        $this->assertSame(15, $asked, 'two delivery pages, two lists and a pick, in each of three states');
    }

    public function test_no_source_of_a_page_reaches_for_the_network(): void
    {
        $files = Finder::create()->files()
            ->in([app_path('Modules/Sites'), app_path('Modules/Orders'), app_path('Modules/Delivery'), resource_path('views/sites')])
            ->append([base_path('routes/prokat.php'), public_path('js/calculator.js'), public_path('js/cart-add.js'), public_path('js/checkout-delivery.js')])->name(['*.php', '*.js']);
        $scanned = 0;
        $offenders = [];
        foreach ($files as $file) {
            $scanned++;
            if ($file->getFilename() === 'Loader.php') {
                continue;
            }
            if (preg_match('~\bHttp::|\bcurl_|GuzzleHttp|novaposhta\.ua|fsockopen|stream_socket_client|file_get_contents\(\s*[\'"]https?:~', $file->getContents()) === 1) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders, 'only the loader (called by the console command) speaks to the carrier');
        $this->assertGreaterThan(40, $scanned);
    }

    public function test_the_loader_is_called_by_the_console_command_and_by_no_one_else(): void
    {
        $callers = [];
        foreach (Finder::create()->files()->in([app_path(), base_path('routes'), resource_path()])->name('*.php') as $file) {
            if ($file->getFilename() !== 'Loader.php' && preg_match('~NovaPoshta\\\\Loader\b|new Loader\b|\(Loader::class\)~', $file->getContents()) === 1) {
                $callers[] = $file->getFilename();
            }
        }
        sort($callers);

        $this->assertSame(['NovaPoshtaLoadCommand.php'], $callers);
    }

    // 4. the lists

    public function test_the_list_of_cities_is_a_prefix_search_of_our_tables_sorted_and_labelled_like_legacy(): void
    {
        $this->loaded();
        NovaPoshtaCity::create(['ref' => $this->uuid(50), 'name' => 'Київське', 'area' => 'Одеська', 'load_id' => NovaPoshtaLoad::first()->id]);

        $body = $this->get($this->at('/nova-poshta/cities/?q=Ки'))->assertOk()->assertJsonCount(2, 'data')->json('data');

        $this->assertSame(['Київ', 'Київське'], array_column($body, 'name'));
        $this->assertSame('Київ — Київська обл.', $body[0]['label']);
        $this->assertSame(self::KYIV, $body[0]['ref']);
        $this->get($this->at('/nova-poshta/cities/?q=К'))->assertExactJson(['data' => []]);
        $this->get($this->at('/nova-poshta/cities/'))->assertExactJson(['data' => []]);
        $this->get($this->at('/nova-poshta/cities/?q=%25'))->assertExactJson(['data' => []]);
        $this->get($this->at('/nova-poshta/cities/?q=Львів'))->assertJsonPath('data.0.ref', self::LVIV);
    }

    public function test_the_list_of_branches_is_the_cities_own_by_number(): void
    {
        $this->loaded();

        $body = $this->get($this->at('/nova-poshta/branches/?city='.self::KYIV))->assertOk()->json('data');

        $this->assertSame([1, 2], array_column($body, 'number'));
        $this->assertSame(['Відділення №1', 'Відділення №2'], array_column($body, 'name'));
        $this->assertSame('Київ, вул. Тестова, 1', $body[0]['address']);
        $this->get($this->at('/nova-poshta/branches/?city=not-a-key'))->assertExactJson(['data' => []]);
        $this->get($this->at('/nova-poshta/branches/'))->assertExactJson(['data' => []]);
    }

    public function test_the_lists_carry_no_cookie_and_the_address_has_a_trailing_slash(): void
    {
        $this->loaded();

        $response = $this->get($this->at('/nova-poshta/cities/?q=Ки'))->assertOk();

        $this->assertSame([], $response->headers->getCookies());
        $this->get($this->at('/nova-poshta/cities?q=Ки'))->assertStatus(301);
    }

    // 5. the pick lands in the fields

    public function test_the_page_offers_the_lists_when_the_directory_is_fresh(): void
    {
        $this->loaded();
        $this->walkToDelivery();

        $this->deliveryPage()->assertSee('data-np-cities="/nova-poshta/cities/"', false)->assertSee('name="city_ref"', false)
            ->assertSee('name="branch_ref"', false)->assertSee('id="np-cities"', false)->assertSee('/js/checkout-delivery.js?v=', false)
            ->assertSee('name="city"', false);
    }

    public function test_three_orders_take_their_city_and_branch_from_the_directory_by_key(): void
    {
        $this->loaded();
        $this->carrierIsDown();
        $picks = [
            [self::KYIV, $this->uuid(2), 'Київ', 'Відділення №1', 'Київ, вул. Тестова, 1'],
            [self::LVIV, $this->uuid(4), 'Львів', 'Відділення №6', 'Львів, вул. Тестова, 6'],
            [self::ODESA, $this->uuid(5), 'Одеса', 'Відділення №9', 'Одеса, вул. Тестова, 9'],
        ];

        foreach ($picks as [$cityRef, $branchRef, $city, $branch, $address]) {
            // The text the visitor typed is not what lands: the directory's names are.
            $order = $this->place(['method' => 'nova_poshta', 'city' => 'ки', 'branch_name' => 'щось', 'branch_address' => '', 'city_ref' => $cityRef, 'branch_ref' => $branchRef]);

            $this->assertSame(DeliveryMethod::NovaPoshtaBranch, $order->delivery_method);
            $this->assertSame([$city, $branch, $address], [$order->delivery_city, $order->delivery_branch_name, $order->delivery_branch_address]);
            $this->assertNull($order->delivery_address);
            $this->assertSame(0.0, (float) $order->shipping_amount);
        }
        $this->assertSame(3, Order::query()->where('channel', 'site')->count());
        Http::assertNothingSent();
    }

    public function test_a_branch_of_another_city_or_a_made_up_key_picks_nothing_of_it(): void
    {
        $this->loaded();

        // The branch belongs to Lviv, the city is Kyiv: the city is taken, the branch text stays as typed.
        $order = $this->place(['method' => 'nova_poshta', 'city' => 'x', 'branch_name' => 'Моє відділення', 'branch_address' => 'моя адреса', 'city_ref' => self::KYIV, 'branch_ref' => $this->uuid(3)]);
        $this->assertSame(['Київ', 'Моє відділення', 'моя адреса'], [$order->delivery_city, $order->delivery_branch_name, $order->delivery_branch_address]);

        $order = $this->place(['method' => 'nova_poshta', 'city' => 'Мій', 'branch_name' => 'Моє', 'city_ref' => '00000000-0000-0000-0000-999999999999', 'branch_ref' => "x' OR 1=1"]);
        $this->assertSame(['Мій', 'Моє'], [$order->delivery_city, $order->delivery_branch_name]);
    }

    public function test_a_pick_is_taken_only_for_the_nova_poshta_way(): void
    {
        $this->loaded();

        $order = $this->place(['method' => 'address', 'city' => 'Харків', 'address' => 'вул. Дослідна, 5', 'city_ref' => self::KYIV, 'branch_ref' => $this->uuid(1)]);

        $this->assertSame(['Харків', null, null, 'вул. Дослідна, 5'], [$order->delivery_city, $order->delivery_branch_name, $order->delivery_branch_address, $order->delivery_address]);
    }

    public function test_a_page_sent_back_keeps_the_pick(): void
    {
        $this->loaded();
        $this->walkToDelivery();

        $this->post($this->at('/checkout/delivery/'), ['method' => 'nova_poshta', 'city' => '', 'branch_name' => '', 'city_ref' => self::LVIV, 'branch_ref' => ''])
            ->assertStatus(200 + 222)->assertSee('value="'.self::LVIV.'"', false)->assertSee('value="Львів"', false);
    }
}
