<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-485: one run of the stock sync - a preview or an import - from the legacy's `shop_stocksync_run`.
 * The counters are the legacy's, name for name: how many rows the file had, how many were valid, matched,
 * unmatched, ambiguous, and how many SKUs had their stock, price or used price changed, or were zeroed.
 *
 * What differs, and why:
 *
 * - `supplier_id` is a real foreign key (the legacy keeps a bare int). A run without its profile is not
 *   data, it is wreckage; the project's own rule is to add the keys the legacy lacks.
 * - `contact_id` (a Webasyst contact) becomes `user_id` on our `users`, nullable: a run started by the
 *   scheduler has no person behind it, and `0` is not a person either.
 * - `start_datetime` / `finish_datetime` keep their meaning as `started_at` / `finished_at`; the row's own
 *   `timestamps()` say when the record was written, which is a different question.
 * - `error` stays `text` and is for OUR message. A credential never goes into it (P-485, and the warning in
 *   CLAUDE.md about this very table in the legacy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_sync_supplier_id')->constrained('stock_sync_suppliers')->cascadeOnDelete();
            $table->string('mode', 16)->default('preview');
            $table->string('source_type', 16)->default('upload');
            $table->string('file_name')->default('');
            $table->string('status', 16)->default('running');

            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('rows_valid')->default(0);
            $table->unsignedInteger('rows_matched')->default(0);
            $table->unsignedInteger('rows_unmatched')->default(0);
            $table->unsignedInteger('rows_ambiguous')->default(0);
            $table->unsignedInteger('skus_stock')->default(0);
            $table->unsignedInteger('skus_price')->default(0);
            $table->unsignedInteger('skus_used')->default(0);
            $table->unsignedInteger('skus_zeroed')->default(0);

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('error')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['stock_sync_supplier_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_sync_runs');
    }
};
