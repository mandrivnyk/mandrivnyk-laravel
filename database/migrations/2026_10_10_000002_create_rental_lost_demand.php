<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-194 / ADR 0010 item 5: the record of demand the shop could not cover, per model.
 *
 * One row is ONE PRESS of the button "write this down as lost demand" on the order form, by a
 * manager who was looking at a collision. The system shows the collision; the manager decides it
 * is a loss (ADR 0010: the manager displaces, not the system). Nothing is folded: a press is a
 * row, two presses on two different requests are two rows.
 *
 * `asked`, `taken`, `capacity` and `shortfall` are what the manager SAW on the screen at that
 * moment (a snapshot for context), not the ground for the row: the row exists because a person
 * pressed. `capacity` and `shortfall` are NULL when the model's capacity was unknown ("not known",
 * not zero, P-107); a model with no entered capacity is still a lost demand if the manager says so.
 *
 * Nothing about the client: no name, no phone, no order id. `actor_id` is the staff user who
 * pressed. The moment is `created_at`. There is no status column: nothing changes a row afterwards.
 *
 * Self-contained, reads no class of the application (P-98). Rows after this migration: 0, because
 * nothing wrote this before. This migration had not been applied anywhere when it was rewritten
 * (P-194 reopened 2026-10-10: no table and no `migrations` row on dev), so it was corrected in place.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rental_lost_demand')) {
            return;
        }

        Schema::create('rental_lost_demand', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_product_id')->constrained('catalogue_products');
            $table->date('date_from');
            $table->date('date_to');
            $table->unsignedInteger('asked')->comment('shown: how many the request asked for');
            $table->unsignedInteger('taken')->comment('shown: how many the overlapping bookings took at their busiest day');
            $table->unsignedInteger('capacity')->nullable()->comment('shown: how many the shop has; NULL = capacity unknown');
            $table->unsignedInteger('shortfall')->nullable()->comment('shown: asked + taken - capacity, never negative; NULL = unknown, not zero');
            $table->foreignId('actor_id')->constrained('users');
            $table->timestamps();
            $table->index(['created_at', 'catalogue_product_id'], 'lost_demand_report');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_lost_demand');
    }
};
