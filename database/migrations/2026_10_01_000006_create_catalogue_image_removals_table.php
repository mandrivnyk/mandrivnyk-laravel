<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P-53 (docs/tasks/P-53-removals-table.md): the trace a human-removed
     * legacy photo leaves, surviving both the row (which is deleted) and the
     * state of the disk (which an empty database also lacks).
     *
     * `legacy_id` is the id of a `shop_product_images` row in legacy, not ours:
     * unique, no foreign key. `removed_by` is nullable with nullOnDelete
     * (ADR 0013): a deleted staff member does not take the trace with them.
     * No `created_at`/`updated_at`: `removed_at` is the only moment this row
     * records, and it is never edited.
     */
    public function up(): void
    {
        Schema::create('catalogue_image_removals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->unique();
            $table->timestamp('removed_at');
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_image_removals');
    }
};
