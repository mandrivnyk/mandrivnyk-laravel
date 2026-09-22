<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Тариф".
     *
     * Stored sparsely on purpose: a day with no configured price is simply
     * not written as a row, rather than written as zero (unlike legacy's
     * always-present `price_1..price_14` columns). `rental_tariffs.tier_count`
     * carries the step boundary separately — see that table's migration and
     * the P-01 pitfall documented on App\Modules\Rental\Pricing\Tariff.
     * No `legacy_id`: not listed in the document, and there is no
     * corresponding legacy row per tier (legacy's tiers are columns on a
     * single product row).
     */
    public function up(): void
    {
        Schema::create('rental_tariff_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tariff_id')->constrained('rental_tariffs')->cascadeOnDelete();
            $table->unsignedSmallInteger('day');
            $table->decimal('price', 12, 2);
            $table->timestamps();

            $table->unique(['tariff_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_tariff_tiers');
    }
};
