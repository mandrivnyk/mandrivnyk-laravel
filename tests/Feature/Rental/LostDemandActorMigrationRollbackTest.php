<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Availability\LostDemand;
use App\Modules\Rental\Models\CatalogueProduct;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-342: the author of a lost-demand row may be absent (the site's request). `up()` makes `actor_id` nullable and keeps
 * its foreign key; `down()` puts NOT NULL back, and refuses while a row without an author exists. No `RefreshDatabase`
 * (DDL commits in MariaDB).
 */
class LostDemandActorMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const FILE = '2026_10_18_000002_make_lost_demand_actor_nullable';

    protected function tearDown(): void
    {
        try {
            DB::table('rental_lost_demand')->whereNull('actor_id')->delete();
            DB::table('catalogue_products')->where('slug', 'p342-rollback')->delete();
            Artisan::call('migrate');
        } finally {
            parent::tearDown();
        }
    }

    private function nullable(): string
    {
        return (string) DB::selectOne("select is_nullable n from information_schema.columns where table_schema = database() and table_name = 'rental_lost_demand' and column_name = 'actor_id'")->n;
    }

    private function hasUsersKey(): bool
    {
        return DB::table('information_schema.key_column_usage')->where('table_schema', DB::raw('database()'))
            ->where('table_name', 'rental_lost_demand')->where('column_name', 'actor_id')->where('referenced_table_name', 'users')->exists();
    }

    public function test_up_makes_the_author_optional_keeping_its_key_and_down_puts_it_back(): void
    {
        Artisan::call('migrate');
        $this->assertSame('YES', $this->nullable());
        $this->assertTrue($this->hasUsersKey(), 'the foreign key to users stays');

        $this->rollBackMigrationFiles([self::FILE]);
        $this->assertSame('NO', $this->nullable());
        $this->assertTrue($this->hasUsersKey());

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame('YES', $this->nullable());
    }

    public function test_a_row_without_an_author_is_written_by_the_action_and_stops_the_rollback(): void
    {
        Artisan::call('migrate');
        $product = CatalogueProduct::create(['slug' => 'p342-rollback', 'is_rentable' => true, 'servicing_days' => 1, 'is_published' => true]);
        (new LostDemand)->record(null, $product, CarbonImmutable::parse('2031-07-12'), CarbonImmutable::parse('2031-07-15'), 2);
        $this->assertSame(1, DB::table('rental_lost_demand')->whereNull('actor_id')->count());

        try {
            $this->rollBackMigrationFiles([self::FILE]);
            $this->fail('the rollback must refuse while a row has no author');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('no author', $e->getMessage().Artisan::output());
        }
        $this->assertSame('YES', $this->nullable());
    }

    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::FILE.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringNotContainsString('App\\', $code);
    }
}
