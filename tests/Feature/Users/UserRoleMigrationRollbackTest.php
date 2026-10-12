<?php

namespace Tests\Feature\Users;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-67: `down()` drops `users.role` and nothing else; `up()` gives every
 * staff user full_access explicitly and leaves the others without a role.
 * No RefreshDatabase (DDL commits implicitly in MariaDB).
 */
class UserRoleMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    /** P-249: `is_staff` is put back first, since this migration reads it when it runs again. P-248: the foreign key from `users.role` to `roles` goes first, or the column cannot be dropped. */
    private const MIGRATIONS = ['2026_10_12_000003_drop_is_staff_from_users', '2026_10_12_000001_create_roles_and_role_powers', '2026_10_02_000003_add_role_to_users_table'];

    protected function tearDown(): void
    {
        DB::table('users')->whereIn('email', ['p67-staff@example.test', 'p67-plain@example.test'])->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rollback_drops_only_the_column_and_migrate_gives_staff_full_access(): void
    {
        Artisan::call('migrate');
        $columns = Schema::getColumnListing('users');
        $this->assertContains('role', $columns);
        $this->assertSame(
            'varchar(16)',
            collect(Schema::getColumns('users'))->firstWhere('name', 'role')['type'],
        );

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertSame(array_values(array_diff($columns, ['role'])), array_values(array_diff(Schema::getColumnListing('users'), ['is_staff'])));
        DB::table('users')->insert([
            ['name' => 's', 'email' => 'p67-staff@example.test', 'password' => 'x', 'is_staff' => true],
            ['name' => 'p', 'email' => 'p67-plain@example.test', 'password' => 'x', 'is_staff' => false],
        ]);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $this->assertSame($columns, Schema::getColumnListing('users'));
        $this->assertSame('full_access', DB::table('users')->where('email', 'p67-staff@example.test')->value('role'));
        $this->assertNull(DB::table('users')->where('email', 'p67-plain@example.test')->value('role'));
        $this->assertFalse(Schema::hasColumn('users', 'is_staff'), 'P-249: the flag was dropped again by the later migration');
    }
}
