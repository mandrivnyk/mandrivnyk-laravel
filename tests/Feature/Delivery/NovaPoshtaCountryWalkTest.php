<?php

namespace Tests\Feature\Delivery;

use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\NovaPoshta\Directory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Support\Delivery\FakeCarrier;
use Tests\TestCase;

/**
 * P-366: the load walks the country - `getWarehouses` with no city, page by page - on a stand-in carrier with the size the owner
 * measured on 2026-10-18 (`info.totalCount` 55 137). NOTHING here is a live number: the cities, the postomats and the missing Russian
 * fields are made by the generator below, so the figures this test pins are the generator's, and the live ones are for the first
 * real run (the command prints them).
 */
class NovaPoshtaCountryWalkTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const TOTAL = 55137;

    protected function tearDown(): void
    {
        Http::swap(new HttpFactory);
        gc_collect_cycles();
        parent::tearDown();
    }

    private function uuid(int $n): string
    {
        return sprintf('00000000-0000-0000-0000-%012d', $n);
    }

    /**
     * Row number $i of 55 137; five to a city. Every 11th row is a postomat, every 13th is not Working (a row that is both counts as
     * a postomat, the order of the loader's checks). Every 7th row has no `ShortAddressRu`, every 17th no `DescriptionRu`, every city
     * whose number divides by 4 has no `CityDescriptionRu`.
     *
     * @return array<string, string>
     */
    private function row(int $i): array
    {
        $city = intdiv($i - 1, 5) + 1;
        $row = [
            'Ref' => $this->uuid($i), 'CityRef' => $this->uuid(1000000 + $city), 'CityDescription' => "Місто $city", 'SettlementAreaDescription' => 'Область',
            'Number' => (string) $i, 'Description' => "Відділення №$i", 'ShortAddress' => "вул. Тестова, $i",
            'CategoryOfWarehouse' => $i % 11 === 0 ? 'Postomat' : 'Branch', 'WarehouseStatus' => $i % 13 === 0 ? 'NotWorking' : 'Working',
        ];
        if ($city % 4 !== 0) {
            $row['CityDescriptionRu'] = "Город $city";
        }
        if ($i % 17 !== 0) {
            $row['DescriptionRu'] = "Отделение №$i";
        }
        if ($i % 7 !== 0) {
            $row['ShortAddressRu'] = "ул. Тестовая, $i";
        }

        return $row;
    }

    private function carrierGives(array|\Closure $rows): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(['api.novaposhta.ua/*' => $rows instanceof \Closure ? $rows : FakeCarrier::answering($rows)]);
        config(['services.nova_poshta.key' => 'ZZ-NP-KEY-366']);
    }

    public function test_the_whole_country_is_111_calls_not_11230_and_the_numbers_are_the_generators(): void
    {
        $this->carrierGives(FakeCarrier::generating(self::TOTAL, fn (int $i): array => $this->row($i)));

        $code = Artisan::call('nova-poshta:load');
        $out = Artisan::output();
        $this->assertSame(0, $code, $out);

        $calls = FakeCarrier::warehouseCalls();
        $this->assertCount(111, $calls, '55 137 rows at 500 a page: 110 full pages and 137 rows');
        Http::assertSentCount(111);
        foreach ($calls as $i => $call) {
            $this->assertArrayNotHasKey('CityRef', $call['methodProperties']);
            $this->assertSame((string) ($i + 1), $call['methodProperties']['Page']);
        }

        // Expected, counted from the generator's rules written out here, not taken from the loader.
        $postomats = $notWorking = 0;
        $kept = [];
        for ($i = 1; $i <= self::TOTAL; $i++) {
            if ($i % 11 === 0) {
                $postomats++;
            } elseif ($i % 13 === 0) {
                $notWorking++;
            } else {
                $kept[$i] = intdiv($i - 1, 5) + 1;
            }
        }
        $cities = count(array_unique($kept));
        $this->assertSame([$cities, count($kept)], [NovaPoshtaCity::count(), NovaPoshtaBranch::count()]);
        $this->assertSame(self::TOTAL, $postomats + $notWorking + NovaPoshtaBranch::count(), 'every row is kept or counted as left out');
        $this->assertStringContainsString(sprintf('Loaded %d cities and %d branches', $cities, count($kept)), $out);
        $this->assertStringContainsString(sprintf('Walked 111 pages, %d rows; left out as legacy does: %d postomats, %d branches not Working.', self::TOTAL, $postomats, $notWorking), $out);

        $noRuAddress = count(array_filter(array_keys($kept), fn (int $i): bool => $i % 7 === 0));
        $this->assertSame($noRuAddress, app(Directory::class)->withoutSecondAddress());
        $this->assertStringContainsString(sprintf('Without a Russian address (shown in Ukrainian on /ru/): %d of %d branches.', $noRuAddress, count($kept)), $out);
        $noRuCity = count(array_filter(array_unique($kept), fn (int $c): bool => $c % 4 === 0));
        $this->assertSame($noRuCity, app(Directory::class)->withoutSecondName()['cities']);
    }

    public function test_the_dry_run_on_the_same_country_says_111_pages_after_one_call(): void
    {
                $this->carrierGives(FakeCarrier::generating(self::TOTAL, fn (int $i): array => $this->row($i)));

        $this->assertSame(0, Artisan::call('nova-poshta:load', ['--dry-run' => true]));

        $out = Artisan::output();
        $this->assertStringContainsString('The carrier lists 55137 branches', $out);
        $this->assertStringContainsString('A full load would make 111 calls: 111 pages of 500 rows', $out);
        Http::assertSentCount(1);
    }

    public function test_the_russian_page_shows_the_russian_city_and_the_russian_address_and_falls_back_where_there_is_none(): void
    {
        $city = $this->uuid(900);
        $rows = [
            ['Ref' => $this->uuid(1), 'CityRef' => $city, 'CityDescription' => 'Львів', 'CityDescriptionRu' => 'Львов', 'SettlementAreaDescription' => 'Львівська', 'Number' => '1',
                'Description' => 'Відділення №1', 'DescriptionRu' => 'Отделение №1', 'ShortAddress' => 'вул. Шевченка, 1', 'ShortAddressRu' => 'ул. Шевченко, 1', 'CategoryOfWarehouse' => 'Branch', 'WarehouseStatus' => 'Working'],
            ['Ref' => $this->uuid(2), 'CityRef' => $city, 'CityDescription' => 'Львів', 'CityDescriptionRu' => 'Львов', 'SettlementAreaDescription' => 'Львівська', 'Number' => '2',
                'Description' => 'Відділення №2', 'ShortAddress' => 'вул. Друга, 2', 'CategoryOfWarehouse' => 'Branch', 'WarehouseStatus' => 'Working'],
            ['Ref' => $this->uuid(3), 'CityRef' => $this->uuid(901), 'CityDescription' => 'Київ', 'CityDescriptionRu' => 'Киев', 'SettlementAreaDescription' => 'Київська', 'Number' => '7',
                'Description' => 'Відділення №7', 'DescriptionRu' => 'Отделение №7', 'ShortAddress' => 'вул. Хрещатик, 7', 'ShortAddressRu' => 'ул. Крещатик, 7', 'CategoryOfWarehouse' => 'Branch', 'WarehouseStatus' => 'Working'],
            ['Ref' => $this->uuid(4), 'CityRef' => $this->uuid(902), 'CityDescription' => 'Одеса', 'SettlementAreaDescription' => 'Одеська', 'Number' => '9',
                'Description' => 'Відділення №9', 'ShortAddress' => 'вул. Дерибасівська, 9', 'CategoryOfWarehouse' => 'Branch', 'WarehouseStatus' => 'Working'],
        ];
        $this->carrierGives($rows);
        $this->assertSame(0, Artisan::call('nova-poshta:load'), Artisan::output());

        $this->assertSame(['Киев', 'ул. Крещатик, 7'], [
            $this->get($this->at('/nova-poshta/cities/?q=Ки&lang=ru'))->json('data.0.name'),
            $this->get($this->at('/nova-poshta/branches/?city='.$this->uuid(901).'&lang=ru'))->json('data.0.address'),
        ]);
        $this->assertSame(['Одеса', 'вул. Дерибасівська, 9'], [
            $this->get($this->at('/nova-poshta/cities/?q=Од&lang=ru'))->json('data.0.name'),
            $this->get($this->at('/nova-poshta/branches/?city='.$this->uuid(902).'&lang=ru'))->json('data.0.address'),
        ], 'no Russian field from the carrier: the Ukrainian one, as before');

        $ru = $this->get($this->at('/nova-poshta/branches/?city='.$city.'&lang=ru'))->assertOk()->json('data');
        $this->assertSame(['ул. Шевченко, 1', 'вул. Друга, 2'], array_column($ru, 'address'), 'the Russian address where the carrier gave it, the Ukrainian where it did not');
        $this->assertSame(['Отделение №1', 'Відділення №2'], array_column($ru, 'name'));
        $this->assertSame('Львов', $this->get($this->at('/nova-poshta/cities/?q=Ль&lang=ru'))->json('data.0.name'));

        $uk = $this->get($this->at('/nova-poshta/branches/?city='.$city))->assertOk()->json('data');
        $this->assertSame(['вул. Шевченка, 1', 'вул. Друга, 2'], array_column($uk, 'address'), 'the Ukrainian page is untouched');
    }
}
