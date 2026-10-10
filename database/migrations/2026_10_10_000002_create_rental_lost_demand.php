<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-194 / ADR 0010 item 5: the record of demand the shop could not cover, per model.
 *
 * One row is one view of a collision by a manager on the order form, folded by the rules in the
 * application's `LostDemand` class. It holds the model, the asked period, how many were asked,
 * how many were already taken at the busiest day of that period, how many the shop has, and the
 * shortfall (asked + taken - capacity, never negative). It holds nothing about the client: no
 * name, no phone, no order id. `actor_id` is the manager who looked (a staff user, not a client).
 *
 * `outcome` is `varchar(16)` (P-35, no enum): `open` (the last view still showed a shortfall,
 * this is the lost demand), `cleared` (the manager then moved to a period that fits) or
 * `booked` (a booking of the model was saved over this period afterwards, so it is not a loss).
 *
 * Self-contained, reads no class of the application (P-98). Rows after this migration: 0, because
 * nothing wrote this before; there is nothing to fill in from.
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
            $table->unsignedInteger('asked');
            $table->unsignedInteger('taken');
            $table->unsignedInteger('capacity');
            $table->unsignedInteger('shortfall');
            $table->foreignId('actor_id')->constrained('users');
            $table->string('outcome', 16);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();
            $table->index(['actor_id', 'catalogue_product_id', 'outcome'], 'lost_demand_fold');
            $table->index(['outcome', 'last_seen_at'], 'lost_demand_report');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_lost_demand');
    }
};
