<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Каталог".
     *
     * `slug` lives here, not on the translation, because the address is
     * shared between locales (ADR 0009). `min_rental_days` and
     * `deposit_amount` are nullable per the document (override / "inherit
     * default" sentinel, ADR 0014 deviation 2). `deposit_amount` is
     * decimal(15,2) — docs/architecture/rental-schema.md, "Точність
     * грошових колонок" — matching `DepositResolver`'s rounding.
     * `store_product_id` is nullable and has no FK constraint: the Store
     * module's products table does not exist yet in this codebase.
     *
     * `status` is a plain string, not a PHP-enum cast: the document names
     * the column but does not enumerate its values, and the task's enum
     * list (role, condition, fleet-unit status, booking status, occupancy
     * cause) does not include it — see the port report.
     */
    public function up(): void
    {
        Schema::create('rental_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_category_id')->constrained('rental_categories');
            $table->string('slug')->unique();
            $table->string('article');
            $table->string('status');
            $table->string('condition');
            $table->unsignedInteger('min_rental_days')->nullable();
            $table->unsignedInteger('max_quantity');
            $table->unsignedInteger('servicing_days');
            $table->decimal('deposit_amount', 15, 2)->nullable();
            $table->unsignedBigInteger('store_product_id')->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->index('store_product_id');
            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_products');
    }
};
