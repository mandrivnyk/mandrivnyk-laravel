<?php

namespace Tests\Feature\Rental;

use App\Console\Commands\DevGuardedMigrateCommand;
use App\Modules\Rental\Console\Commands\RentalCatalogueImagesPruneOrphansCommand;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P-228. Every deletion here happens in a throw-away tree (`Storage::fake('public')` lives under
 * storage/framework/testing); nothing under storage/app/public is ever touched.
 *
 * Fixture: product A (alive) with a 2000px photo and a 80px photo (the narrow-source fallback writes a
 * derivative at the photo's own width), product B (alive, no image rows, one stray file), an image row
 * whose path lies in a directory of no product (777), two orphan directories (9001 with a nested folder,
 * 9002), and what must never be looked at: `catalogue/categories/…`, a loose file in `catalogue/`, a nested
 * folder in a live directory.
 */
class OrphanImagesCommandTest extends TestCase
{
    use RefreshDatabase;

    private const STRAY = 'a stray file beside live ones';

    private string $home = '';

    private CatalogueProduct $a;

    private CatalogueProduct $b;

    /** @var list<string> */
    private array $live = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->a = CatalogueProduct::create(['slug' => 'a', 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
        $this->b = CatalogueProduct::create(['slug' => 'b', 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);

        $this->photo($this->a, "catalogue/{$this->a->id}/1-big.jpg", 2000);
        $this->photo($this->a, "catalogue/{$this->a->id}/2-small.jpg", 80);
        $this->photo($this->a, 'catalogue/777/3-elsewhere.jpg', 2000);

        $files = Storage::disk('public');
        $files->put("catalogue/{$this->a->id}/1-big-2.jpg", self::STRAY);
        $files->put("catalogue/{$this->b->id}/old-upload.jpg", 'abc');
        $files->put("catalogue/{$this->b->id}/old-upload-400.webp", 'abcd');
        $files->put("catalogue/{$this->a->id}/sub/keep.txt", 'a folder inside a live directory is not looked at');

        $files->put('catalogue/9001/x.jpg', 'xx');
        $files->put('catalogue/9001/x-160.avif', 'xxx');
        $files->put('catalogue/9001/nested/y.jpg', 'yyyy');
        $files->put('catalogue/9002/z.jpg', 'z');

        $files->put('catalogue/categories/5/cat.jpg', 'category picture');
        $files->put('catalogue/categories/9001/cat.jpg', 'a category named like an orphan directory');
        $files->put('catalogue/loose.txt', 'loose');
    }

    protected function tearDown(): void
    {
        if ($this->home !== '') {
            config(['database.default' => $this->home]);
        }
        parent::tearDown();
    }

    /** A row and every file a row of that width could own: the original and each derivative. */
    private function photo(CatalogueProduct $product, string $path, int $width): void
    {
        CatalogueImage::create([
            'catalogue_product_id' => $product->id, 'path' => $path, 'original_filename' => basename($path),
            'ext' => 'jpg', 'width' => $width, 'height' => 100, 'size' => 10, 'sort' => 0,
        ]);
        $derivatives = app(ImageDerivativeService::class);
        $paths = array_merge([$path], $derivatives->possibleDerivativePaths($path, $width));
        foreach ($paths as $p) {
            Storage::disk('public')->put($p, 'live');
            $this->live[] = $p;
        }
    }

    /** @return array<string, string> path => md5 of every file on the disk */
    private function disk(): array
    {
        $out = [];
        foreach (Storage::disk('public')->allFiles() as $path) {
            $out[$path] = md5((string) Storage::disk('public')->get($path));
        }
        ksort($out);

        return $out;
    }

    /** @return array<string, mixed> */
    private function database(): array
    {
        return [
            'images' => DB::table('catalogue_images')->orderBy('id')->get()->all(),
            'removals' => DB::table('catalogue_image_removals')->orderBy('id')->get()->all(),
            'products' => DB::table('catalogue_products')->count(),
        ];
    }

    public function test_without_the_flag_it_prints_the_finding_and_neither_disk_nor_database_changes(): void
    {
        CatalogueImageRemoval::create(['source' => 'product', 'legacy_id' => 5, 'removed_at' => now()]);
        $disk = $this->disk();
        $database = $this->database();

        $this->artisan('rental:catalogue:images:prune-orphans')
            ->expectsOutputToContain('Вид 1. Каталоги без товару: 2 каталогів, 4 файлів, 10 байт')
            ->expectsOutputToContain('catalogue/9001  3 файлів, 9 байт')
            ->expectsOutputToContain('catalogue/9002  1 файлів, 1 байт')
            ->expectsOutputToContain('Вид 2. Зайві файли в живих каталогах: 3 файлів у 2 каталогах, '.(strlen(self::STRAY) + 7).' байт')
            ->expectsOutputToContain('Разом: 7 файлів, '.(strlen(self::STRAY) + 17).' байт')
            ->expectsOutputToContain('Нічого не видалено')
            ->assertSuccessful();

        $this->assertSame($disk, $this->disk(), 'not one file moved, appeared or changed');
        $this->assertEquals($database, $this->database(), 'not one row moved, appeared or changed');
    }

    public function test_the_two_kinds_are_counted_apart(): void
    {
        $found = app(\App\Modules\Rental\Images\OrphanImageFinder::class)->find();

        $this->assertSame(['catalogue/9001', 'catalogue/9002'], array_keys($found['directories']));
        $this->assertSame(
            ['catalogue/9001/nested/y.jpg', 'catalogue/9001/x-160.avif', 'catalogue/9001/x.jpg'],
            array_keys($found['directories']['catalogue/9001']),
            'kind 1 takes everything in the directory, nested folders too',
        );
        $this->assertSame(
            ["catalogue/{$this->a->id}", "catalogue/{$this->b->id}"],
            array_keys($found['files']),
        );
        $this->assertSame(["catalogue/{$this->a->id}/1-big-2.jpg"], array_keys($found['files']["catalogue/{$this->a->id}"]));
        $this->assertSame(
            ["catalogue/{$this->b->id}/old-upload-400.webp", "catalogue/{$this->b->id}/old-upload.jpg"],
            array_keys($found['files']["catalogue/{$this->b->id}"]),
            'a live directory with a product but no rows: its files are stray, the directory stays',
        );
    }

    public function test_with_the_flag_it_removes_exactly_what_it_found_and_nothing_in_the_database(): void
    {
        $before = $this->disk();
        $database = $this->database();

        $this->artisan('rental:catalogue:images:prune-orphans', ['--delete' => true])
            ->expectsOutputToContain('Видалено файлів: 7')
            ->assertSuccessful();

        $after = $this->disk();
        $removed = array_keys(array_diff_key($before, $after));
        sort($removed);
        $expected = ['catalogue/9001/nested/y.jpg', 'catalogue/9001/x-160.avif', 'catalogue/9001/x.jpg', 'catalogue/9002/z.jpg',
            "catalogue/{$this->a->id}/1-big-2.jpg", "catalogue/{$this->b->id}/old-upload-400.webp", "catalogue/{$this->b->id}/old-upload.jpg"];
        sort($expected);
        $this->assertSame(
            $expected,
            $removed,
            'the removed set is exactly the set that was printed',
        );
        $this->assertEquals(array_diff_key($before, array_flip($expected)), $after, 'every other file is byte for byte as it was');
        $this->assertSame([], Storage::disk('public')->directories('catalogue/9001'), 'an orphan directory goes once nothing is left in it');
        $this->assertFalse(Storage::disk('public')->exists('catalogue/9002'));
        $this->assertTrue(Storage::disk('public')->exists("catalogue/{$this->b->id}"), 'a live directory stays even when it was emptied');
        $this->assertEquals($database, $this->database());
        $this->assertSame(0, Artisan::call('rental:catalogue:images:prune-orphans'), 'second run is a no-op');
        $this->assertStringContainsString('Разом: 0 файлів', Artisan::output());
    }

    public function test_a_live_file_is_never_taken_original_or_any_derivative(): void
    {
        Artisan::call('rental:catalogue:images:prune-orphans', ['--delete' => true]);

        foreach ($this->live as $path) {
            $this->assertTrue(Storage::disk('public')->exists($path), "{$path} belongs to a row and must stay");
        }
        $this->assertContains("catalogue/{$this->a->id}/2-small-80.avif", $this->live, 'the narrow-source fallback derivative is in the fixture');
        $this->assertContains("catalogue/{$this->a->id}/1-big-1600.jpg", $this->live);
    }

    public function test_categories_the_loose_file_and_folders_inside_a_live_directory_are_not_litter(): void
    {
        Artisan::call('rental:catalogue:images:prune-orphans', ['--delete' => true]);

        foreach (['catalogue/categories/5/cat.jpg', 'catalogue/categories/9001/cat.jpg', 'catalogue/loose.txt', "catalogue/{$this->a->id}/sub/keep.txt"] as $kept) {
            $this->assertTrue(Storage::disk('public')->exists($kept), "{$kept} is not the command's business");
        }
        $this->assertStringNotContainsString('categories', Artisan::output());
    }

    public function test_a_directory_with_a_row_pointing_into_it_is_alive_even_without_a_product(): void
    {
        $found = app(\App\Modules\Rental\Images\OrphanImageFinder::class)->find();

        $this->assertArrayNotHasKey('catalogue/777', $found['directories']);
        $this->assertArrayNotHasKey('catalogue/777', $found['files']);
    }

    public function test_it_says_where_it_may_run_by_the_name_of_the_database(): void
    {
        $this->assertTrue(RentalCatalogueImagesPruneOrphansCommand::mayRunOn('mandrivnyk_app'), 'dev: that is where the litter is');
        $this->assertTrue(RentalCatalogueImagesPruneOrphansCommand::mayRunOn('mandrivnyk_app_test'));
        $this->assertTrue(RentalCatalogueImagesPruneOrphansCommand::mayRunOn('mandrivnyk_app_test_p228_test_2'));
        $this->assertFalse(RentalCatalogueImagesPruneOrphansCommand::mayRunOn('mandrivnyk_app_prod'), 'dev is matched exactly, not by prefix');
        $this->assertFalse(RentalCatalogueImagesPruneOrphansCommand::mayRunOn('mandrivnyk'));
        $this->assertFalse(RentalCatalogueImagesPruneOrphansCommand::mayRunOn('prokat'));
        $this->assertFalse(RentalCatalogueImagesPruneOrphansCommand::mayRunOn(''));
        $this->assertTrue(DevGuardedMigrateCommand::isGuarded('mandrivnyk_app'), 'the migrate guard is true for dev; this predicate is not its reuse');
        $this->assertStringStartsWith(DevGuardedMigrateCommand::TEST_PREFIX, (string) DB::connection()->getDatabaseName(), 'the other tests here really run on a test database');
    }

    public function test_it_refuses_elsewhere_names_the_database_and_removes_nothing(): void
    {
        $before = $this->disk();
        $this->home = config('database.default');
        config(['database.connections.elsewhere' => array_merge(config('database.connections.'.$this->home), ['database' => 'mandrivnyk_app_live']), 'database.default' => 'elsewhere']);
        DB::purge('elsewhere');

        $this->artisan('rental:catalogue:images:prune-orphans', ['--delete' => true])
            ->expectsOutputToContain('Відмова: на базі (mandrivnyk_app_live) файли зображень не шукаються і не видаляються.')
            ->assertFailed();
        $this->artisan('rental:catalogue:images:prune-orphans')->expectsOutputToContain('mandrivnyk_app_live')->assertFailed();

        $this->assertSame($before, $this->disk(), 'a refused run touched no file');
    }

    public function test_there_is_no_flag_that_lifts_the_guard_and_the_command_is_registered(): void
    {
        $command = $this->app->make(RentalCatalogueImagesPruneOrphansCommand::class);
        $this->assertSame(['delete'], array_keys($command->getDefinition()->getOptions()) === [] ? [] : array_values(array_intersect(array_keys($command->getDefinition()->getOptions()), ['delete', 'force', 'no-guard', 'unsafe', 'yes'])));
        $this->assertArrayHasKey('rental:catalogue:images:prune-orphans', Artisan::all());
    }
}
