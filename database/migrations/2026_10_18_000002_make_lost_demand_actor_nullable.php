<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * P-342: the storefront's request writes lost demand with no person behind it - the visitor is not a
 * user, and no service user is created (owner's decision, 2026-10-18: the empty actor is already the
 * norm, 4437 of 4499 order events). `actor_id` becomes nullable; NULL reads "the site".
 *
 * The foreign key to `users` stays: only the nullability moves. The table held 0 rows when this was
 * written (measured 2026-10-18), so the change costs one ALTER and moves no data.
 *
 * Self-contained, reads no class of the application (P-98). `down()` refuses to run while a row
 * without an author exists: making the column NOT NULL again would have to invent one or delete the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE rental_lost_demand MODIFY actor_id BIGINT UNSIGNED NULL');
    }

    public function down(): void
    {
        if (DB::table('rental_lost_demand')->whereNull('actor_id')->exists()) {
            throw new RuntimeException('rental_lost_demand holds rows written by the site (actor_id is NULL); they have no author to put back.');
        }

        DB::statement('ALTER TABLE rental_lost_demand MODIFY actor_id BIGINT UNSIGNED NOT NULL');
    }
};
