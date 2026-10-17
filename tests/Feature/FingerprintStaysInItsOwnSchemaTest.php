<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\PressesLikeTheBrowser;
use Tests\TestCase;

/**
 * P-316: the fingerprint of the tests' helper reads the tables of its own database and no other. A table that
 * exists only in a sibling schema must not enter it (it used to, through the unqualified listing, and then
 * `DB::table()` failed with 1146 on the table this database does not have).
 */
class FingerprintStaysInItsOwnSchemaTest extends TestCase
{
    use PressesLikeTheBrowser;

    public function test_a_table_in_a_sibling_schema_is_not_read(): void
    {
        $sibling = DB::connection()->getDatabaseName().'_p316_sibling';
        $table = 'p316_only_in_the_sibling';

        DB::statement("create database if not exists `{$sibling}`");
        try {
            DB::statement("create table `{$sibling}`.`{$table}` (id int primary key)");

            $this->assertContains($table, Schema::getTableListing(schemaQualified: false), 'the control: the unqualified listing does see the sibling');
            $this->assertFalse(Schema::hasTable($table));

            // Would throw 1146 if the fingerprint listed the sibling's table and read it in this database.
            $this->assertSame(32, strlen($this->fingerprint()));
        } finally {
            DB::statement("drop database if exists `{$sibling}`");
        }
    }
}
