<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-550: a static page that a person has edited in the admin is OURS. `static_pages.ours_since` is that fact and the
 * moment it began: NULL = the legacy still owns the page (the import writes it, the reconciliation compares it),
 * a time = from then on neither does. It is set at the first edit and never moved: each edit is a row of
 * `static_page_events`, which says who and when, and which fields by NAME - never a text.
 *
 * `static_page_events` outlives the page like the other journals do (P-523): `page_label` is text, and the foreign key
 * to the page and to the author is nulled, not cascaded. There is no column that could hold a text of a page.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('static_pages', 'ours_since')) {
            Schema::table('static_pages', function (Blueprint $table) {
                $table->timestamp('ours_since')->nullable();
            });
        }

        if (! Schema::hasTable('static_page_events')) {
            Schema::create('static_page_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('static_page_id')->nullable()->constrained('static_pages')->nullOnDelete();
                $table->string('page_label', 255);
                $table->string('type', 16);
                $table->timestamp('occurred_at');
                $table->text('note');
                $table->timestamps();

                $table->index('occurred_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('static_page_events');

        if (Schema::hasColumn('static_pages', 'ours_since')) {
            Schema::table('static_pages', function (Blueprint $table) {
                $table->dropColumn('ours_since');
            });
        }
    }
};
