<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Бронювання".
     *
     * `order_id` has no FK constraint: the Orders module's table does not
     * exist yet in this codebase. `status` is a plain string with a PHP
     * enum cast (App\Modules\Rental\Enums\BookingStatus) for the strength
     * ladder from ADR 0010: request -> verbal -> paid -> issued -> returned,
     * plus cancelled.
     *
     * `unit_price`/`total_price` are decimal(15,4) and `deposit_amount` is
     * decimal(15,2) — docs/architecture/rental-schema.md, "Точність
     * грошових колонок": PriceCalculator::money() rounds to 4 places and
     * DepositResolver to 2; decimal(12,2) would silently truncate what the
     * calculator already computed.
     */
    public function up(): void
    {
        Schema::create('rental_bookings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->foreignId('rental_product_id')->constrained('rental_products');
            $table->unsignedInteger('quantity');
            $table->date('date_from');
            $table->date('date_to');
            $table->unsignedInteger('billed_days');
            $table->boolean('is_weekend');
            $table->decimal('unit_price', 15, 4);
            $table->decimal('total_price', 15, 4);
            $table->decimal('deposit_amount', 15, 2);
            $table->string('status');
            $table->string('channel');
            $table->foreignId('pickup_location_id')->constrained('locations');
            $table->foreignId('return_location_id')->constrained('locations');
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_bookings');
    }
};
