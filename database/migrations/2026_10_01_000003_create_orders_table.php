<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/order-schema.md, "orders" (P-50).
     *
     * `customer_id` has NO foreign key: there is no customers table and none
     * will be until the personal-data decision is made. Same pattern as
     * `rental_bookings.order_id`. It is never null: an order without a
     * customer does not exist.
     *
     * `site`, `status`, `channel`, `discount_reason` are varchar(16) plain
     * strings; their values live in PHP enums, not in the database
     * (CLAUDE.md, P-35). Money is decimal(15,4), like `rental_bookings`:
     * PriceCalculator::money() rounds to four places, and the 15,2 of
     * `deposits` would silently truncate two of them.
     *
     * Deliberately absent (document, "Чого в orders немає навмисно"):
     * is_paid, paid_at, payment_source, transaction_id, expires_at, and any
     * aggregate deposit amount.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('site', 16);
            $table->unsignedBigInteger('customer_id');
            $table->string('status', 16);
            $table->string('channel', 16);
            $table->foreignId('pickup_location_id')->nullable()->constrained('locations');
            $table->foreignId('return_location_id')->nullable()->constrained('locations');
            $table->string('currency', 3);
            $table->decimal('total_amount', 15, 4);
            $table->decimal('discount_amount', 15, 4);
            $table->string('discount_reason', 16)->nullable();
            $table->decimal('shipping_amount', 15, 4);
            $table->text('comment')->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->index('customer_id');
            $table->index('status');
            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
