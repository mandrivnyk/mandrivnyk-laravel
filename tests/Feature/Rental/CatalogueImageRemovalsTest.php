<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-53: `catalogue_image_removals`. No RefreshDatabase (DDL commits implicitly
 * in MariaDB); the test removes its own rows. The rollback is by file name
 * (RollsBackMigrationFiles). The list holds the file alone: no later migration
 * references this table or its columns, and the `users` table it points to is
 * older, so it is not rolled back first.
 */
class CatalogueImageRemovalsTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_01_000006_create_catalogue_image_removals_table';

    /** P-56 adds `source` to this table, so its down() must run before this file's own down(). */
    private const LATER = '2026_10_01_000008_add_source_to_catalogue_image_removals_table';

    protected function tearDown(): void
    {
        Artisan::call('migrate');
        DB::table('catalogue_image_removals')->where('legacy_id', '>=', 9_000_000)->delete();
        DB::table('users')->where('email', 'like', 'p53-%')->delete();

        parent::tearDown();
    }

    /** Runs the migration file itself again, so the assertions test it and not whatever an earlier run left behind. */
    private function migrateTheFileAfresh(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::LATER, self::MIGRATION]);
        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
    }

    private function staff(string $email): User
    {
        return User::forceCreate(['name' => 'P53', 'email' => $email, 'password' => 'x']);
    }

    public function test_the_table_has_exactly_the_documented_columns(): void
    {
        $this->migrateTheFileAfresh();
        $columns = collect(Schema::getColumns('catalogue_image_removals'))->keyBy('name');

        $this->assertSame(['id', 'source', 'legacy_id', 'removed_at', 'removed_by'], $columns->keys()->all());
        $this->assertFalse($columns['legacy_id']['nullable']);
        $this->assertStringContainsString('bigint', $columns['legacy_id']['type']);
        $this->assertStringContainsString('unsigned', $columns['legacy_id']['type']);
        $this->assertFalse($columns['removed_at']['nullable']);
        $this->assertTrue($columns['removed_by']['nullable']);
        $foreignKeys = Schema::getForeignKeys('catalogue_image_removals');
        $this->assertCount(1, $foreignKeys, 'only removed_by may be a foreign key');
        $this->assertSame(['removed_by'], $foreignKeys[0]['columns']);
        $this->assertSame('users', $foreignKeys[0]['foreign_table']);
        $this->assertSame('set null', strtolower($foreignKeys[0]['on_delete']));

        $this->assertFalse($columns['source']['nullable']);
    }

    public function test_the_same_legacy_id_cannot_be_recorded_twice(): void
    {
        $this->migrateTheFileAfresh();
        CatalogueImageRemoval::create(['source' => 'product', 'legacy_id' => 9_000_001, 'removed_at' => now()]);

        $this->expectException(QueryException::class);
        CatalogueImageRemoval::create(['source' => 'product', 'legacy_id' => 9_000_001, 'removed_at' => now()]);
    }

    public function test_the_trace_survives_the_deletion_of_the_user_who_removed(): void
    {
        $this->migrateTheFileAfresh();
        $user = $this->staff('p53-staff@example.test');
        $removal = CatalogueImageRemoval::create(['source' => 'product', 'legacy_id' => 9_000_002, 'removed_at' => now(), 'removed_by' => $user->id]);
        $this->assertSame($user->id, $removal->fresh()->remover->id);

        \DB::table('users')->where('id', $user->id)->delete(); // P-248: a model delete is refused; this test is about the foreign key, which is the database's

        $kept = CatalogueImageRemoval::where('legacy_id', 9_000_002)->first();
        $this->assertNotNull($kept, 'the trace must outlive the user');
        $this->assertNull($kept->removed_by);
    }

    public function test_rolling_back_drops_the_table_and_migrating_brings_it_back(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('catalogue_image_removals'));

        $this->rollBackMigrationFiles([self::LATER, self::MIGRATION]);
        $this->assertFalse(Schema::hasTable('catalogue_image_removals'), 'down() must drop the table');
        $this->assertTrue(Schema::hasTable('users'), 'rollback must not touch other tables');
        $this->assertTrue(Schema::hasTable('catalogue_images'), 'rollback must not touch other tables');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('catalogue_image_removals'));
    }
}
