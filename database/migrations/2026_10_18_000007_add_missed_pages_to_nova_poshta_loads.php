<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-367-a-load-that-missed-pages-reads-as-fresh.md. A load that skipped pages used to look like any other:
 * the row said only when it finished. Now the row says how complete it was, which is what "fresh" has to read.
 *
 * `pages_failed`   - how many pages of the walk did not answer (0 = the load answered ALL of them). Default 0, so a load written
 *                    before this card reads as complete: it recorded nothing about it, and we do not guess.
 * `failed_pages`   - the numbers of those pages, a JSON list, every one of them (nothing is cut).
 * `failed_why`     - a JSON object, the reason of a skip => how many pages (timeout, connection, http_502, ...).
 *
 * Self-contained, reads no class of the application (P-98).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nova_poshta_loads', function (Blueprint $table) {
            $table->unsignedSmallInteger('pages_failed')->default(0)->after('branches');
            $table->text('failed_pages')->nullable()->after('pages_failed');
            $table->text('failed_why')->nullable()->after('failed_pages');
        });
    }

    public function down(): void
    {
        Schema::table('nova_poshta_loads', function (Blueprint $table) {
            $table->dropColumn(['pages_failed', 'failed_pages', 'failed_why']);
        });
    }
};
