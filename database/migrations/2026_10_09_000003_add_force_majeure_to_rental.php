<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-183: the kind of a cancellation, the refund as a fact, and the offer of other gear.
 *
 * There are no payments in the system and this does not add any: `rental_booking_refunds` is a fact
 * a person recorded (who, when, how much, which booking), not a movement on an account; it has no
 * balance and nothing is summed from it. The amount is named by the manager, never derived.
 *
 * `rental_bookings.cancellation_kind` is `varchar(16)`, not an enum (P-35). NULL means "no kind":
 * a booking not cancelled, or cancelled before this card (unknown). The values are the strings
 * `client` and `force_majeure`; this migration reads no class of the application (P-98).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('rental_bookings', 'cancellation_kind')) {
            Schema::table('rental_bookings', function (Blueprint $table) {
                $table->string('cancellation_kind', 16)->nullable()->after('status');
            });
        }

        if (! Schema::hasTable('rental_booking_refunds')) {
            Schema::create('rental_booking_refunds', function (Blueprint $table) {
                $table->id();
                $table->foreignId('booking_id')->constrained('rental_bookings');
                $table->decimal('amount', 15, 2);
                $table->timestamp('refunded_at');
                $table->foreignId('refunded_by')->constrained('users');
                $table->string('note')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rental_booking_offers')) {
            Schema::create('rental_booking_offers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('booking_id')->constrained('rental_bookings');
                $table->string('offered');
                $table->timestamp('offered_at');
                $table->foreignId('offered_by')->constrained('users');
                $table->string('answer', 16)->nullable();
                $table->timestamp('answered_at')->nullable();
                $table->foreignId('answered_by')->nullable()->constrained('users');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_booking_offers');
        Schema::dropIfExists('rental_booking_refunds');

        if (Schema::hasColumn('rental_bookings', 'cancellation_kind')) {
            Schema::table('rental_bookings', function (Blueprint $table) {
                $table->dropColumn('cancellation_kind');
            });
        }
    }
};
