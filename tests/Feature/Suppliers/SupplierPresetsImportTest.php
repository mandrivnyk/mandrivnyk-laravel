<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Suppliers\Enums\StockSyncAuth;
use App\Modules\Suppliers\Etl\LegacySupplierPresetRepository;
use App\Modules\Suppliers\Etl\SupplierPresetImport;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\ColumnMap;
use App\Modules\Suppliers\PriceList\Source\FetchFailure;
use App\Modules\Suppliers\PriceList\Source\FetchReason;
use App\Modules\Suppliers\PriceList\Source\PriceListFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * P-514: the legacy's five supplier profiles move in and their credentials stay behind.
 *
 * The rows below are not invented: they are three of the five as the legacy really holds them,
 * read on 27.10 through `legacy_ro` with the four credential columns never selected. The suite does
 * not reach the legacy database (it runs on the in-memory test server), so the rows are fed in -
 * which is also what makes the main assertion possible, because a fixture that CARRIED credentials
 * is the only way to prove the import drops them.
 */
class SupplierPresetsImportTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<object> */
    private function legacyRows(): array
    {
        return array_map(fn (array $row) => (object) $row, [
            [
                'id' => 1, 'code' => 'own', 'name' => 'Власний склад', 'enabled' => 0, 'sort' => 10,
                'source_type' => 'upload', 'source_path' => '', 'source_url' => '', 'media_url' => '',
                'auth_type' => 'none', 'sheet_index' => 0, 'skip_rows' => 0,
                'column_map' => '{"match":"barcode","match_target":"scanbarcode","quantity_mode":"number","price_round_mode":"file","price_round_step":1,"barcode":6,"vendor_code":0,"name":null,"brand":10,"color":3,"size":2,"price":4,"price_opt":null,"quantity":1}',
                'brands' => '[]',
                'price_multiplier' => '1.000000', 'price_round' => 0, 'default_quantity' => 0,
                'update_price' => 1, 'update_stock' => 1, 'zero_missing' => 1,
                'used_update' => 1, 'used_multiplier' => '0.700000', 'used_round' => 100,
                // The four that must not travel. They are here, filled, on purpose.
                'auth_login' => 'should-not-travel', 'auth_password' => 'should-not-travel',
                'auth_url' => 'https://should-not-travel.example/', 'auth_extra' => '{"password_field":"pass"}',
            ],
            [
                'id' => 2, 'code' => 'terra_incognita', 'name' => 'Terra Incognita', 'enabled' => 1, 'sort' => 20,
                'source_type' => 'url', 'source_path' => '', 'source_url' => 'https://example.test/price', 'media_url' => '',
                'auth_type' => 'form', 'sheet_index' => 0, 'skip_rows' => 0,
                'column_map' => '{"match":"barcode","match_target":"scanbarcode","quantity_mode":"flag","price_round_mode":"file","price_round_step":1,"barcode":3,"vendor_code":null,"name":0,"brand":null,"color":null,"size":null,"price":9,"price_opt":8,"quantity":4}',
                'brands' => '["Terra Incognita (Украина)","Trezeta","Vasque","Kayland"]',
                'price_multiplier' => '1.000000', 'price_round' => 0, 'default_quantity' => 100,
                'update_price' => 1, 'update_stock' => 1, 'zero_missing' => 1,
                'used_update' => 1, 'used_multiplier' => '0.700000', 'used_round' => 100,
                'auth_login' => '', 'auth_password' => 'should-not-travel',
                'auth_url' => '', 'auth_extra' => '{"password_field":"pass"}',
            ],
            [
                'id' => 6, 'code' => 'travel_extreme', 'name' => 'Travel Extreme', 'enabled' => 1, 'sort' => 60,
                'source_type' => 'url', 'source_path' => '', 'source_url' => 'https://example.test/te', 'media_url' => '',
                'auth_type' => 'none', 'sheet_index' => 0, 'skip_rows' => 4,
                'column_map' => '{"match":"vendor_code","match_target":"sku","quantity_mode":"flag","price_round_mode":"file","price_round_step":1,"barcode":2,"vendor_code":1,"name":3,"brand":null,"color":3,"size":null,"price":18,"price_opt":12,"quantity":6}',
                'brands' => '["BCA","Fire-Maple (Китай)","Travel Extreme (Украина)"]',
                'price_multiplier' => '1.000000', 'price_round' => 0, 'default_quantity' => 100,
                'update_price' => 1, 'update_stock' => 1, 'zero_missing' => 1,
                'used_update' => 1, 'used_multiplier' => '0.700000', 'used_round' => 100,
                'auth_login' => '', 'auth_password' => '', 'auth_url' => '', 'auth_extra' => '{}',
            ],
        ]);
    }

    public function test_the_credential_columns_are_never_even_asked_for(): void
    {
        // Not «read and then not printed»: the four are absent from the SELECT. A `SELECT *` on this
        // very table once printed two live passwords into a session (CLAUDE.md).
        $this->assertSame([], array_intersect(
            LegacySupplierPresetRepository::COLUMNS,
            LegacySupplierPresetRepository::CREDENTIALS
        ));

        $sql = DB::connection('legacy_prokat')->table('shop_stocksync_supplier')
            ->select(LegacySupplierPresetRepository::COLUMNS)->toSql();
        foreach (LegacySupplierPresetRepository::CREDENTIALS as $column) {
            $this->assertStringNotContainsString($column, $sql, 'the query itself must not name '.$column);
        }
        $this->assertStringContainsString('auth_type', $sql, 'the KIND of entrance does travel, so the form can say what is missing');
    }

    public function test_the_profiles_arrive_and_their_credentials_do_not(): void
    {
        $plan = SupplierPresetImport::run($this->legacyRows(), apply: true);

        $this->assertSame(3, $plan['written']);
        $this->assertSame(3, StockSyncSupplier::count());
        $this->assertSame(1, StockSyncSupplier::where('is_enabled', false)->count(), '«own» is switched off in the legacy too');
        $this->assertSame('own', StockSyncSupplier::where('is_enabled', false)->value('code'));

        // THE MAIN ASSERTION OF THE CARD. The fixtures above carry logins, passwords, login urls and
        // auth_extra; none of it is in the database afterwards.
        foreach (StockSyncSupplier::all() as $profile) {
            $this->assertSame('', $profile->auth_login, $profile->code);
            $this->assertNull($profile->auth_password, $profile->code);
            $this->assertSame('', $profile->auth_url, $profile->code);
            $this->assertNull($profile->auth_extra, $profile->code);
            $this->assertNull($profile->variant_rules, $profile->code.': in the legacy db.php, not in its live table');
        }
        $this->assertSame(0, StockSyncSupplier::where('auth_login', 'like', '%should-not-travel%')->count());

        // The kind of entrance DID travel, so the form can show which one is missing.
        $this->assertSame(StockSyncAuth::Form, StockSyncSupplier::where('code', 'terra_incognita')->first()->auth_type);
        $this->assertSame(StockSyncAuth::None, StockSyncSupplier::where('code', 'own')->first()->auth_type);
    }

    public function test_the_column_layout_travelled_word_for_word(): void
    {
        SupplierPresetImport::run($this->legacyRows(), apply: true);
        $te = StockSyncSupplier::where('code', 'travel_extreme')->first();

        $fromLegacyJson = ColumnMap::of($this->legacyRows()[2]->column_map);
        $fromOurProfile = ColumnMap::of($te->column_map);
        $this->assertEquals($fromLegacyJson, $fromOurProfile, 'the stored map yields the same object as the legacy JSON');

        // The two axes and the three settings the legacy keys carry, named rather than counted.
        $this->assertSame('vendor_code', $fromOurProfile->match->value);
        $this->assertSame('sku', $fromOurProfile->matchTarget->value);
        $this->assertSame('flag', $fromOurProfile->quantityMode->value);
        $this->assertSame('file', $fromOurProfile->roundMode->value);
        $this->assertSame(1, $fromOurProfile->roundStep);
        $this->assertSame(18, $fromOurProfile->column('price'), 'the layout is carried, not corrected to the file we happen to hold');
        $this->assertSame(4, $te->skip_rows);
    }

    public function test_the_brands_arrived_as_a_list_with_the_cyrillic_whole(): void
    {
        SupplierPresetImport::run($this->legacyRows(), apply: true);

        $terra = StockSyncSupplier::where('code', 'terra_incognita')->first();
        $this->assertIsArray($terra->brands, 'a list, not the JSON string it was stored as');
        $this->assertSame(['Terra Incognita (Украина)', 'Trezeta', 'Vasque', 'Kayland'], $terra->brands);
        $this->assertSame([], StockSyncSupplier::where('code', 'own')->first()->brands);
        $this->assertSame('Власний склад', StockSyncSupplier::where('code', 'own')->first()->name);
    }

    public function test_a_second_run_duplicates_nothing_and_changes_nothing(): void
    {
        SupplierPresetImport::run($this->legacyRows(), apply: true);
        $before = StockSyncSupplier::orderBy('code')->get()->map->only(['code', 'name', 'sort', 'skip_rows', 'default_quantity'])->all();

        $again = SupplierPresetImport::run($this->legacyRows(), apply: true);

        $this->assertSame(0, $again['written'], 'nothing was written the second time');
        $this->assertSame(['own', 'terra_incognita', 'travel_extreme'], $again['keep']);
        $this->assertSame(3, StockSyncSupplier::count());
        $this->assertSame($before, StockSyncSupplier::orderBy('code')->get()->map->only(['code', 'name', 'sort', 'skip_rows', 'default_quantity'])->all());
    }

    public function test_overwrite_updates_but_keeps_what_the_owner_typed_in(): void
    {
        SupplierPresetImport::run($this->legacyRows(), apply: true);

        // The owner does by hand what the import refuses to do: enters the entrance.
        $terra = StockSyncSupplier::where('code', 'terra_incognita')->first();
        $terra->auth_password = 'the owner typed this';
        $terra->auth_login = 'dealer';
        $terra->sort = 999;
        $terra->save();

        $rows = $this->legacyRows();
        $plan = SupplierPresetImport::run($rows, apply: true, force: true);

        $this->assertSame(3, $plan['written']);
        $this->assertSame(['own', 'terra_incognita', 'travel_extreme'], $plan['update']);
        $this->assertSame(3, StockSyncSupplier::count(), 'updated, not duplicated');

        $terra->refresh();
        $this->assertSame(20, $terra->sort, '--overwrite does bring the legacy value back');
        $this->assertSame('the owner typed this', $terra->auth_password, 'and it does NOT erase a password entered by hand');
        $this->assertSame('dealer', $terra->auth_login);
    }

    public function test_a_profile_without_credentials_refuses_by_name_and_sends_nothing(): void
    {
        Http::preventStrayRequests();
        SupplierPresetImport::run($this->legacyRows(), apply: true);
        $terra = StockSyncSupplier::where('code', 'terra_incognita')->first();

        try {
            PriceListFetcher::fetch($terra);
            $this->fail('a form entrance with no password must refuse');
        } catch (FetchFailure $failure) {
            $this->assertSame(FetchReason::NoCredentials, $failure->reason);
            $this->assertStringContainsString('облікових даних', $failure->reason->sentence());
        }

        // The refusal came BEFORE any request: an empty password was never posted anywhere.
        Http::assertNothingSent();
    }
}
