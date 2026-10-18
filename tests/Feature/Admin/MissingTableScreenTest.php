<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-209: the screen "Чого не вистачало" with its table really gone (the migration rolled back by
 * file name, as on dev before `--path` is run). No RefreshDatabase: DDL commits in MariaDB.
 */
class MissingTableScreenTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const FILE = '2026_10_10_000002_create_rental_lost_demand';

    /** P-342: alters that table, so it is rolled back with it and is pending with it: two files wait, not one. */
    private const ALTERED_BY = '2026_10_18_000002_make_lost_demand_actor_nullable';

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_screen_says_the_table_is_missing_and_names_the_migration_instead_of_a_stack_trace(): void
    {
        $user = User::factory()->fullAccess()->create();
        $this->rollBackMigrationFiles([self::FILE, self::ALTERED_BY]);
        $this->assertFalse(Schema::hasTable('rental_lost_demand'));

        try {
            $this->actingAs($user);
            $response = $this->get('/admin/lost-demand');

            $response->assertStatus(503);
            $response->assertSee('таблиці «rental_lost_demand» немає', false);
            $response->assertSee(self::FILE);
            $response->assertDontSee('Internal Server Error');
            $response->assertDontSee('SQLSTATE');

            $this->get('/admin')->assertOk()->assertSee('Ненакочених міграцій: 2.')->assertSee(self::FILE)->assertSee(self::ALTERED_BY);
        } finally {
            Artisan::call('migrate');
        }

        $this->get('/admin/lost-demand')->assertOk();
        $this->get('/admin')->assertOk()->assertDontSee('data-pending-migrations', false);
        \DB::table('users')->where('id', $user->id)->delete(); // P-248: a model delete is refused; the fixture is cleaned by query
    }

    public function test_other_database_errors_keep_the_usual_page(): void
    {
        \Route::middleware('web')->get('admin/p209-other-error', fn () => \DB::select('select * from where'));

        $user = User::factory()->fullAccess()->create();
        try {
            $response = $this->actingAs($user)->get('/admin/p209-other-error');

            $response->assertStatus(500);
            $response->assertDontSee('data-missing-'.'table', false);
        } finally {
            \DB::table('users')->where('id', $user->id)->delete(); // P-248: a model delete is refused; the fixture is cleaned by query
        }
    }
}
