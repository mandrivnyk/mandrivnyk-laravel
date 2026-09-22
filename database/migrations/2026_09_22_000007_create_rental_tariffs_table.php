<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Тариф".
     *
     * `tier_count` is stored explicitly, default 14, and is deliberately
     * independent of how many rows exist in `rental_tariff_tiers` — see
     * that table's migration and App\Modules\Rental\Pricing\Tariff.
     *
     * `weekend_mode` is nullable ("успадкувати, увімкнути, вимкнути",
     * ADR 0014 deviation 1/3).
     */
    public function up(): void
    {
        Schema::create('rental_tariffs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_product_id')->constrained('rental_products');
            $table->string('currency');
            $table->decimal('price_next', 12, 2);
            $table->unsignedSmallInteger('tier_count')->default(14);
            $table->string('weekend_mode')->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_tariffs');
    }
};
