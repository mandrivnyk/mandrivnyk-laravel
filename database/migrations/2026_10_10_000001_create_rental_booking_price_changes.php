<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-196: the journal of changes of a booking's sum, and the ground of a refund.
 *
 * `ReplaceBookedGear` and `ExtendBooking` overwrite `rental_bookings.total_price`, so after either the
 * old sum is nowhere in a column (only in a note, rounded to whole hryvnias and cut at 255 characters,
 * which is not a number). Each change is now a fact: booking, was, now, ground, actor, time (ADR 0013).
 * `was_total` and `now_total` are `decimal(15,4)` like `total_price`. The ground is `varchar(16)`
 * (P-35, no enum): `replacement` or `extension`; this migration reads no class of the application (P-98).
 *
 * `rental_booking_refunds.reason` is the ground of the refund, `varchar(16)` as well: `cancellation` or
 * `replacement`. The default is `cancellation` because every refund written before this card was
 * for a cancelled booking (the only thing P-183 allowed).
 *
 * Rows in the journal after this migration: 0. Measured on dev 2026-10-10: 3 793 bookings, 0 offers of
 * replacement, 0 refunds, 0 replacement events, so there is nothing to fill in and nothing to reconcile.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rental_booking_price_changes')) {
            Schema::create('rental_booking_price_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('booking_id')->constrained('rental_bookings');
                $table->decimal('was_total', 15, 4);
                $table->decimal('now_total', 15, 4);
                $table->string('reason', 16);
                $table->foreignId('actor_id')->constrained('users');
                $table->timestamp('changed_at');
                $table->timestamps();
                $table->index(['booking_id', 'reason']);
            });
        }

        if (! Schema::hasColumn('rental_booking_refunds', 'reason')) {
            Schema::table('rental_booking_refunds', function (Blueprint $table) {
                $table->string('reason', 16)->default('cancellation')->after('refunded_by');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('rental_booking_refunds', 'reason')) {
            Schema::table('rental_booking_refunds', function (Blueprint $table) {
                $table->dropColumn('reason');
            });
        }
        Schema::dropIfExists('rental_booking_price_changes');
    }
};
