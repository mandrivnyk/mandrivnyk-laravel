<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/order-schema.md, "order_items" (P-50).
     *
     * `order_id` is a real FK. `rental_booking_id` is nullable: filled for
     * `kind = rental`, empty for `sale`. Dates, days and weekend live in the
     * booking, not here. Money is decimal(15,4); `quantity` is decimal(15,3)
     * as in legacy. No timestamps: the document lists none.
     */
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('catalogue_product_id')->constrained('catalogue_products');
            $table->foreignId('catalogue_product_variant_id')->constrained('catalogue_product_variants');
            $table->foreignId('rental_booking_id')->nullable()->constrained('rental_bookings');
            $table->string('kind', 16);
            $table->string('name_snapshot');
            $table->decimal('unit_price', 15, 4);
            $table->decimal('quantity', 15, 3);
            $table->decimal('total_price', 15, 4);
            $table->unsignedBigInteger('legacy_id')->nullable();

            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
