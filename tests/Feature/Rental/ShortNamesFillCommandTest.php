<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Console\Commands\RentalCatalogueShortNamesFillCommand;
use Database\Seeders\ProductShortNamesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-257. The seven names the owner dictated live in ProductShortNamesSeeder; the command applies them.
 * Fixture: the seven products by their real catalogue_products.id (not legacy_id), all with an empty short_name,
 * plus one bystander (id 999) that must never be touched.
 */
class ShortNamesFillCommandTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'rental:catalogue:short-names:fill';

    private string $home = '';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...array_keys(ProductShortNamesSeeder::NAMES), 999] as $id) {
            DB::table('catalogue_products')->insert([
                'id' => $id, 'slug' => "p257-{$id}", 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->home !== '') {
            config(['database.default' => $this->home]);
        }
        parent::tearDown();
    }

    /** @return array<int, ?string> */
    private function names(): array
    {
        return DB::table('catalogue_products')->orderBy('id')->pluck('short_name', 'id')->all();
    }

    private function standOn(string $database): void
    {
        $this->home = config('database.default');
        config(['database.connections.elsewhere' => array_merge(config('database.connections.'.config('database.default')), ['database' => $database]), 'database.default' => 'elsewhere']);
        DB::purge('elsewhere');
    }

    public function test_the_seeder_holds_exactly_the_seven_names_the_owner_dictated(): void
    {
        $this->assertSame([
            8 => 'FreeRide', 20 => 'Mountain 80', 60 => 'SOL Fisher', 7 => 'Mojo Vermillon',
            5 => 'Mojo Lemon', 4 => 'SkyFall', 6 => 'маска Clear',
        ], ProductShortNamesSeeder::NAMES);
    }

    public function test_without_the_flag_it_prints_the_plan_and_writes_nothing(): void
    {
        $before = $this->names();

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('id 8   -> FreeRide — буде записано')
            ->expectsOutputToContain('id 6   -> маска Clear — буде записано')
            ->expectsOutputToContain('Буде записано: 7. Уже збігається: 0.')
            ->expectsOutputToContain('Нічого не записано')
            ->assertSuccessful();

        $this->assertSame($before, $this->names());
    }

    public function test_with_the_flag_it_writes_the_seven_and_reading_back_shows_them(): void
    {
        $this->artisan(self::COMMAND, ['--apply' => true])
            ->expectsOutputToContain('Змінено рядків: 7.')
            ->assertSuccessful();

        $read = $this->names();
        foreach (ProductShortNamesSeeder::NAMES as $id => $name) {
            $this->assertSame($name, $read[$id]);
        }
        $this->assertNull($read[999], 'a product nobody named is not touched');
    }

    public function test_the_second_run_changes_nothing_and_says_so_with_a_number(): void
    {
        $this->artisan(self::COMMAND, ['--apply' => true])->assertSuccessful();
        $after = $this->names();
        $updated = DB::table('catalogue_products')->orderBy('id')->pluck('updated_at', 'id')->all();

        $this->artisan(self::COMMAND, ['--apply' => true])
            ->expectsOutputToContain('Буде записано: 0. Уже збігається: 7.')
            ->expectsOutputToContain('Змінено рядків: 0.')
            ->assertSuccessful();

        $this->assertSame($after, $this->names());
        $this->assertSame($updated, DB::table('catalogue_products')->orderBy('id')->pluck('updated_at', 'id')->all());
    }

    public function test_a_non_empty_short_name_is_never_overwritten(): void
    {
        DB::table('catalogue_products')->where('id', 8)->update(['short_name' => 'Free Ride (руками)']);
        DB::table('catalogue_products')->where('id', 4)->update(['short_name' => '']);

        $this->artisan(self::COMMAND, ['--apply' => true])
            ->expectsOutputToContain('вже є «Free Ride (руками)», не перезаписується')
            ->expectsOutputToContain('Змінено рядків: 6.')
            ->assertSuccessful();

        $read = $this->names();
        $this->assertSame('Free Ride (руками)', $read[8]);
        $this->assertSame('SkyFall', $read[4], 'an empty string counts as empty');
    }

    public function test_a_missing_product_is_skipped_and_counted(): void
    {
        DB::table('catalogue_products')->where('id', 60)->delete();

        $this->artisan(self::COMMAND, ['--apply' => true])
            ->expectsOutputToContain('Товару немає: 1.')
            ->expectsOutputToContain('Змінено рядків: 6.')
            ->assertSuccessful();
    }

    public function test_the_seeder_run_alone_fills_the_same_seven_and_overwrites_nothing(): void
    {
        DB::table('catalogue_products')->where('id', 20)->update(['short_name' => 'свій']);

        $this->seed(ProductShortNamesSeeder::class);

        $read = $this->names();
        $this->assertSame('свій', $read[20]);
        $this->assertSame('FreeRide', $read[8]);
    }

    public function test_it_says_where_it_may_run_by_the_name_of_the_database(): void
    {
        $this->assertTrue(RentalCatalogueShortNamesFillCommand::mayRunOn('mandrivnyk_app'));
        $this->assertTrue(RentalCatalogueShortNamesFillCommand::mayRunOn('mandrivnyk_app_test_p257_test_2'));
        $this->assertFalse(RentalCatalogueShortNamesFillCommand::mayRunOn('mandrivnyk_app_prod'));
        $this->assertFalse(RentalCatalogueShortNamesFillCommand::mayRunOn('mandrivnyk'));
        $this->assertFalse(RentalCatalogueShortNamesFillCommand::mayRunOn(''));
    }

    public function test_it_refuses_on_another_database_names_it_and_the_plan_is_refused_too(): void
    {
        $before = $this->names();
        $this->standOn('mandrivnyk_app_live');

        $this->artisan(self::COMMAND, ['--apply' => true])
            ->expectsOutputToContain('Відмова: на базі (mandrivnyk_app_live) короткі назви не пишуться.')
            ->assertFailed();
        $this->artisan(self::COMMAND)->expectsOutputToContain('mandrivnyk_app_live')->assertFailed();

        config(['database.default' => $this->home]);
        $this->assertSame($before, $this->names());
    }

    public function test_there_is_no_flag_that_lifts_the_guard(): void
    {
        $options = array_keys($this->app->make(RentalCatalogueShortNamesFillCommand::class)->getDefinition()->getOptions());
        foreach (['force', 'no-guard', 'unsafe', 'yes'] as $flag) {
            $this->assertNotContains($flag, $options);
        }
    }

    public function test_the_command_is_registered_in_the_application_service_provider_list(): void
    {
        $this->assertArrayHasKey(self::COMMAND, Artisan::all());
        $this->assertStringContainsString(
            'RentalCatalogueShortNamesFillCommand::class,',
            (string) file_get_contents(app_path('Providers/AppServiceProvider.php')),
        );
    }
}
