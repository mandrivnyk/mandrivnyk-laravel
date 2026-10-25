<?php

namespace Tests\Feature\Support;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P-457: two runs at once used to wipe each other's files, because `Storage::fake()` roots its disk at
 * `storage_path('framework/testing/disks/<disk>')` plus the parallel token - the worker number, 1..6 in
 * every run - and cleans that directory at every call. The database prefix did not reach it.
 *
 * `bootstrap/app.php` now moves the storage path of a run under `APP_ENV=testing` to
 * `storage/framework/testing/runs/<DB_DATABASE>`. This test holds that property: remove the block and
 * both assertions below go red, which is how it was proved.
 */
class TestRunHasItsOwnStorageTest extends TestCase
{
    public function test_the_storage_path_of_a_run_is_named_after_its_database_prefix(): void
    {
        $run = (string) ($_SERVER['DB_DATABASE'] ?? $_ENV['DB_DATABASE'] ?? 'mandrivnyk_app_test');

        $this->assertSame(
            base_path('storage/framework/testing/runs/'.preg_replace('/[^A-Za-z0-9_]/', '', $run)),
            storage_path(),
            'a run writes under its own prefix, not into the shared storage of the working tree',
        );
        $this->assertNotSame(base_path('storage'), storage_path());
    }

    public function test_the_fake_disk_lives_inside_that_storage_and_not_in_the_shared_one(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('p457-probe.txt', 'mine');

        $path = Storage::disk('public')->path('p457-probe.txt');

        $this->assertStringStartsWith(storage_path().'/', $path, 'the fake disk must follow the run, not the tree');
        $this->assertFileExists($path);
        $this->assertStringNotContainsString(
            base_path('storage/framework/testing/disks'),
            $path,
            'the old shared directory is exactly what two runs fought over',
        );
    }
}
