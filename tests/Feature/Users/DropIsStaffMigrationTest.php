<?php

namespace Tests\Feature\Users;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-249: the migration that removes `users.is_staff` must not move anyone's access. down() brings
 * the column back set for exactly those whose role holds powers; up() stops (and drops nothing)
 * when the flag and the role disagree for somebody. No RefreshDatabase: DDL commits implicitly.
 */
class DropIsStaffMigrationTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_12_000003_drop_is_staff_from_users';

    private const EMAILS = ['p249-full@example.test', 'p249-cat@example.test', 'p249-none@example.test', 'p249-empty@example.test'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');
        DB::table('users')->whereIn('email', self::EMAILS)->delete();
        DB::table('roles')->where('code', 'p249-empty')->delete();

        parent::tearDown();
    }

    private function user(string $email, ?string $role, ?bool $flag = null): void
    {
        DB::table('users')->insert(['name' => 'x', 'email' => $email, 'password' => 'x', 'role' => $role] + ($flag === null ? [] : ['is_staff' => $flag]));
    }

    public function test_rollback_brings_the_flag_back_for_exactly_those_whose_role_holds_powers(): void
    {
        Artisan::call('migrate');
        DB::table('roles')->insert(['code' => 'p249-empty', 'name' => 'e', 'is_builtin' => false]);
        $this->user('p249-full@example.test', 'full_access');
        $this->user('p249-cat@example.test', 'catalogue_only');
        $this->user('p249-none@example.test', null);
        $this->user('p249-empty@example.test', 'p249-empty');
        $this->assertFalse(Schema::hasColumn('users', 'is_staff'));

        $this->rollBackMigrationFiles([self::MIGRATION]);

        $this->assertTrue(Schema::hasColumn('users', 'is_staff'));
        $flags = DB::table('users')->whereIn('email', self::EMAILS)->pluck('is_staff', 'email')->map(fn ($v) => (int) $v)->all();
        ksort($flags);
        $this->assertSame(['p249-cat@example.test' => 1, 'p249-empty@example.test' => 0, 'p249-full@example.test' => 1, 'p249-none@example.test' => 0], $flags);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertFalse(Schema::hasColumn('users', 'is_staff'));
    }

    public function test_it_refuses_to_drop_the_flag_while_it_and_the_role_disagree(): void
    {
        Artisan::call('migrate');
        foreach ([['p249-none@example.test', null, true], ['p249-cat@example.test', 'catalogue_only', false]] as [$email, $role, $flag]) {
            $this->rollBackMigrationFiles([self::MIGRATION]);
            DB::table('users')->whereIn('email', self::EMAILS)->delete();
            $this->user($email, $role, $flag);

            try {
                Artisan::call('migrate');
                $this->fail("the flag was dropped although {$email} would change access");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Access would change', $e->getMessage());
            }
            $this->assertTrue(Schema::hasColumn('users', 'is_staff'), 'nothing is dropped on refusal');
            DB::table('users')->whereIn('email', self::EMAILS)->delete();
            Artisan::call('migrate');
        }
    }

    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::MIGRATION.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringNotContainsString('App\\', $code);
    }
}
