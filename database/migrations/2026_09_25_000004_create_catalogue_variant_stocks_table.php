<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-14-product-variants.md, docs/architecture/rental-schema.md
 * "Варіанти товару" / "Запас" — **our own** stock, variant x location.
 *
 * Deliberately a separate table from `catalogue_variant_supplier_stocks`:
 * our stock can be pulled off a shelf, a supplier's has to be ordered — the
 * document is explicit that merging them into one table with a flag would
 * repeat the legacy's own mistake of blending its two warehouses.
 *
 * `location_id` has no `onDelete()`, matching every other location FK in
 * this schema (`fleet_units.current_location_id`, `occupancies.location_id`,
 * `rental_bookings.pickup_location_id`/`return_location_id`) — none of them
 * cascade, so deleting a location that still has stock rows is blocked
 * (MariaDB's default RESTRICT) rather than silently discarding quantities.
 * The task card does not decide this explicitly; this is the conservative
 * reading — see the port report's open questions.
 *
 * No `legacy_id`: the card's column list for this table does not include
 * one (own stock is *not* carried over from legacy per the document — "не
 * переносимо"), matching the precedent set by `rental_tariff_tiers` and
 * `occupancies`, which also omit it where the document does not list it.
 *
 * The unique index on `(catalogue_product_variant_id, location_id)` gets an
 * explicit shortened name: the default is 72 characters against MariaDB's
 * 64-char identifier limit, confirmed empirically while writing this
 * migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_variant_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_product_variant_id')->constrained('catalogue_product_variants')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('locations');
            $table->unsignedInteger('quantity');
            $table->timestamps();

            $table->unique(['catalogue_product_variant_id', 'location_id'], 'catalogue_variant_stocks_variant_id_location_id_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_variant_stocks');
    }
};
