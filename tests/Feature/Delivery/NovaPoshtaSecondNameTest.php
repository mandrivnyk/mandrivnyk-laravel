<?php

namespace Tests\Feature\Delivery;

use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\Models\NovaPoshtaLoad;
use App\Modules\Delivery\NovaPoshta\Directory;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Support\Delivery\FakeCarrier;
use Tests\TestCase;

/**
 * P-353: the directory keeps the carrier's two names of a city and of a branch, the lists and the delivery page speak the
 * language of the page, and a name that two rows share is never resolved to "the first".
 *
 * The carrier is never asked: `Http::fake()` stands in for it. The field names the fake uses are the ones the loader reads
 * (Loader's docblock says which are confirmed by the legacy client and which are not).
 */
class NovaPoshtaSecondNameTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const KYIV = '8d5a980d-391c-11dd-90d9-001a92567626';

    private const LVIV = 'db5c88f5-391c-11dd-90d9-001a92567626';

    private const ODESA = 'db5c88d0-391c-11dd-90d9-001a92567626';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.nova_poshta.key' => 'ZZ-NP-KEY-353']);
        Http::preventStrayRequests();

        Location::create(['code' => 'np', 'name' => 'Np', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->product('np-bag');
        $product = CatalogueProduct::query()->where('slug', 'np-bag')->firstOrFail();
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
    }

    private function uuid(int $n): string
    {
        return sprintf('00000000-0000-0000-0000-%012d', $n);
    }

    /** @param array<string, mixed> $over */
    private function row(int $n, string $cityRef, string $city, ?string $cityRu, int $number, string $name, ?string $nameRu, array $over = []): array
    {
        return $over + array_filter([
            'Ref' => $this->uuid($n), 'CityRef' => $cityRef, 'CityDescription' => $city, 'CityDescriptionRu' => $cityRu,
            'SettlementAreaDescription' => 'Область', 'Number' => (string) $number, 'Description' => $name, 'DescriptionRu' => $nameRu,
            'ShortAddress' => "$city, вул. Тестова, $number", 'CategoryOfWarehouse' => 'Branch', 'WarehouseStatus' => 'Working',
        ], fn ($v) => $v !== null);
    }

    /** @param list<array> $rows */
    private function loadRows(array $rows): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(['api.novaposhta.ua/*' => FakeCarrier::answering($rows)]);
        $this->assertSame(0, Artisan::call('nova-poshta:load'), Artisan::output());
    }

    /** Three cities with two branches each; the second branch of Odesa has no Russian name, and so has no Odesa city name. */
    private function threeCities(): void
    {
        $this->loadRows([
            $this->row(1, self::KYIV, 'Київ', 'Киев', 1, 'Відділення №1: вул. Хрещатик', 'Отделение №1: ул. Крещатик'),
            $this->row(2, self::KYIV, 'Київ', 'Киев', 2, 'Відділення №2', 'Отделение №2'),
            $this->row(3, self::LVIV, 'Львів', 'Львов', 5, 'Відділення №5', 'Отделение №5'),
            $this->row(4, self::LVIV, 'Львів', 'Львов', 6, 'Відділення №6', 'Отделение №6'),
            $this->row(5, self::ODESA, 'Одеса', null, 9, 'Відділення №9', 'Отделение №9'),
            $this->row(6, self::ODESA, 'Одеса', null, 10, 'Відділення №10', null),
        ]);
    }

    public function test_the_migration_added_a_nullable_second_name_to_both_tables(): void
    {
        foreach (['nova_poshta_cities', 'nova_poshta_branches'] as $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'name_ru');
            $this->assertNotNull($column, $table);
            $this->assertTrue($column['nullable'], $table);
        }
    }

    public function test_the_loader_keeps_both_names_and_nothing_where_the_carrier_gave_none(): void
    {
        $this->threeCities();

        $this->assertSame(['Київ' => 'Киев', 'Львів' => 'Львов', 'Одеса' => null], NovaPoshtaCity::query()->pluck('name_ru', 'name')->all());
        $this->assertSame('Отделение №5', NovaPoshtaBranch::query()->where('ref', $this->uuid(3))->value('name_ru'));
        $this->assertNull(NovaPoshtaBranch::query()->where('ref', $this->uuid(6))->value('name_ru'));
        $this->assertSame('Відділення №1: вул. Хрещатик', NovaPoshtaBranch::query()->where('ref', $this->uuid(1))->value('name'), 'name stays the Ukrainian one');
    }

    public function test_a_second_load_drops_a_russian_name_the_carrier_took_back(): void
    {
        $this->threeCities();
        $this->loadRows([$this->row(1, self::KYIV, 'Київ', null, 1, 'Відділення №1', null)]);

        $this->assertNull(NovaPoshtaCity::query()->where('ref', self::KYIV)->value('name_ru'));
        $this->assertNull(NovaPoshtaBranch::query()->where('ref', $this->uuid(1))->value('name_ru'));
    }

    public function test_the_lists_show_the_russian_name_for_ru_and_the_ukrainian_for_the_rest(): void
    {
        $this->threeCities();
        $cities = fn (string $query) => $this->get($this->at('/nova-poshta/cities/?q='.urlencode($query)))->assertOk()->json('data');

        $uk = $this->get($this->at('/nova-poshta/cities/?q=Ки'))->assertOk()->json('data');
        $this->assertSame(['Київ'], array_column($uk, 'name'));
        $this->assertSame('Київ — Область обл.', $uk[0]['label']);

        $ru = $this->get($this->at('/nova-poshta/cities/?q=Ки&lang=ru'))->assertOk()->json('data');
        $this->assertSame(['Киев'], array_column($ru, 'name'));
        $this->assertSame('Киев — Область обл.', $ru[0]['label']);

        $this->assertSame('Львов', $this->get($this->at('/nova-poshta/cities/?q=Ль&lang=ru'))->json('data.0.name'), 'a Russian prefix finds the city');
        $this->assertSame('Львів', $this->get($this->at('/nova-poshta/cities/?q=Ль'))->json('data.0.name'));
        $this->assertSame('Львів', $cities('Львів')[0]['name'], 'no language asked for is Ukrainian');

        foreach ([[self::KYIV, ['Відділення №1: вул. Хрещатик', 'Відділення №2'], ['Отделение №1: ул. Крещатик', 'Отделение №2']],
            [self::LVIV, ['Відділення №5', 'Відділення №6'], ['Отделение №5', 'Отделение №6']]] as [$ref, $ukNames, $ruNames]) {
            $this->assertSame($ukNames, array_column($this->get($this->at('/nova-poshta/branches/?city='.$ref))->json('data'), 'name'));
            $this->assertSame($ruNames, array_column($this->get($this->at('/nova-poshta/branches/?city='.$ref.'&lang=ru'))->json('data'), 'name'));
        }
        $this->assertSame('Київ', $this->get($this->at('/nova-poshta/cities/?q=Ки&lang=de'))->json('data.0.name'), 'any language but ru is Ukrainian');
    }

    public function test_where_there_is_no_russian_name_the_ukrainian_one_is_shown_and_counted(): void
    {
        $this->threeCities();

        $this->assertSame('Одеса', $this->get($this->at('/nova-poshta/cities/?q=Од&lang=ru'))->json('data.0.name'));
        $this->assertSame(['Отделение №9', 'Відділення №10'], array_column($this->get($this->at('/nova-poshta/branches/?city='.self::ODESA.'&lang=ru'))->json('data'), 'name'));

        $this->assertSame(['cities' => 1, 'branches' => 1, 'cities_total' => 3, 'branches_total' => 6], app(Directory::class)->withoutSecondName());
        Artisan::call('nova-poshta:load', ['--status' => true]);
        $this->assertStringContainsString('Without a Russian name (shown in Ukrainian on /ru/): 1 of 3 cities, 1 of 6 branches.', Artisan::output());
    }

    public function test_the_delivery_page_tells_the_script_its_language(): void
    {
        $this->threeCities();
        $page = fn (string $prefix) => $this->walkAndOpen($prefix);

        $page('/ru')->assertSee('data-np-lang="ru"', false)->assertSee('id="np-ambiguous"', false);
        $page('')->assertSee('data-np-lang="uk"', false)->assertSee('data-np-cities="/nova-poshta/cities/"', false);
    }

    private function walkAndOpen(string $prefix): \Illuminate\Testing\TestResponse
    {
        $this->flushSession();
        $this->post($this->at($prefix.'/cart/add/'), ['product' => 'np-bag', 'from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => 1])->assertRedirect();
        $this->post($this->at($prefix.'/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);

        return $this->get($this->at($prefix.'/checkout/delivery/'))->assertOk();
    }

    public function test_two_branches_of_one_city_with_the_same_name_are_both_marked_and_neither_is_the_first(): void
    {
        $this->loadRows([
            $this->row(1, self::KYIV, 'Київ', 'Киев', 1, 'Відділення №7', 'Отделение №7', ['ShortAddress' => 'вул. Перша, 1']),
            $this->row(2, self::KYIV, 'Київ', 'Киев', 2, 'Відділення №7', 'Отделение №7', ['ShortAddress' => 'вул. Друга, 2']),
            $this->row(3, self::KYIV, 'Київ', 'Киев', 3, 'Відділення №8', 'Отделение №8'),
            $this->row(4, self::LVIV, 'Львів', 'Львов', 4, 'Відділення №7', 'Отделение №7'),
        ]);

        $kyiv = $this->get($this->at('/nova-poshta/branches/?city='.self::KYIV))->assertOk()->json('data');
        $this->assertSame([true, true, false], array_column($kyiv, 'ambiguous'));
        $this->assertSame(['вул. Перша, 1', 'вул. Друга, 2'], array_slice(array_column($kyiv, 'address'), 0, 2), 'both rows are offered, with their own addresses');
        $this->assertSame([false], array_column($this->get($this->at('/nova-poshta/branches/?city='.self::LVIV))->json('data'), 'ambiguous'), 'the same name in ANOTHER city is no clash');
    }

    public function test_a_clash_in_one_language_only_is_a_clash_on_that_page_only(): void
    {
        $this->loadRows([
            $this->row(1, self::KYIV, 'Київ', 'Киев', 1, 'Відділення А', 'Отделение №1'),
            $this->row(2, self::KYIV, 'Київ', 'Киев', 2, 'Відділення Б', 'Отделение №1'),
        ]);

        $this->assertSame([false, false], array_column($this->get($this->at('/nova-poshta/branches/?city='.self::KYIV))->json('data'), 'ambiguous'));
        $this->assertSame([true, true], array_column($this->get($this->at('/nova-poshta/branches/?city='.self::KYIV.'&lang=ru'))->json('data'), 'ambiguous'));
    }

    public function test_two_cities_with_the_same_label_are_both_marked(): void
    {
        $this->loadRows([
            $this->row(1, self::KYIV, 'Берег', 'Берег', 1, 'Відділення №1', 'Отделение №1', ['SettlementAreaDescription' => 'Закарпатська']),
            $this->row(2, self::LVIV, 'Берег', 'Берег', 1, 'Відділення №1', 'Отделение №1', ['SettlementAreaDescription' => 'Закарпатська']),
            $this->row(3, self::ODESA, 'Берег', 'Берег', 1, 'Відділення №1', 'Отделение №1', ['SettlementAreaDescription' => 'Харківська']),
        ]);

        $data = $this->get($this->at('/nova-poshta/cities/?q=Бе'))->assertOk()->json('data');
        $this->assertSame(
            ['Берег — Закарпатська обл.' => [true, true], 'Берег — Харківська обл.' => [false]],
            collect($data)->groupBy('label')->map(fn ($g) => $g->pluck('ambiguous')->all())->all(),
        );
    }

    public function test_a_pick_that_names_a_city_but_no_branch_leaves_the_branch_text_as_it_arrived(): void
    {
        $this->loadRows([
            $this->row(1, self::KYIV, 'Київ', 'Киев', 1, 'Відділення №7', 'Отделение №7', ['ShortAddress' => 'вул. Перша, 1']),
            $this->row(2, self::KYIV, 'Київ', 'Киев', 2, 'Відділення №7', 'Отделение №7', ['ShortAddress' => 'вул. Друга, 2']),
        ]);
        // What the script sends when it refuses to pick between two equal names: the city key, no branch key, the text as written.
        $this->walkAndOpen('');
        $this->post($this->at('/checkout/delivery/'), [
            'method' => 'nova_poshta', 'city' => 'Київ', 'branch_name' => 'Відділення №7', 'branch_address' => 'вул. Перша, 1',
            'city_ref' => self::KYIV, 'branch_ref' => '',
        ])->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));

        $order = Order::query()->where('channel', 'site')->latest('id')->firstOrFail();
        $this->assertSame(['Київ', 'Відділення №7', 'вул. Перша, 1'], [$order->delivery_city, $order->delivery_branch_name, $order->delivery_branch_address]);
    }

    public function test_an_empty_directory_still_answers_an_empty_list_with_200_and_no_indexing(): void
    {
        $this->assertSame(0, NovaPoshtaLoad::query()->count());

        foreach (['/nova-poshta/cities/?q=Ки&lang=ru', '/nova-poshta/cities/?q=Ки', '/nova-poshta/branches/?city='.self::KYIV.'&lang=ru', '/nova-poshta/branches/?city='.self::KYIV] as $path) {
            $this->get($this->at($path))->assertOk()->assertExactJson(['data' => []])->assertHeader('X-Robots-Tag', 'noindex');
        }
        $this->get($this->at('/sitemap.xml'))->assertOk();
        $this->assertStringNotContainsString('nova-poshta', $this->get($this->at('/sitemap.xml'))->getContent());
    }
}
