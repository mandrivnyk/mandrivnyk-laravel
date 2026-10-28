<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-542: `order_items.variant_role` says what `catalogue_product_variant_id` means on the line - `wish` (a rental
 * line on a NEW variant: the visitor's wish, ADR 0010) or `piece` (the thing itself: a used row, or any sale line).
 * Null for a line without a variant. `varchar(16)`, no enum (P-35).
 *
 * The history is filled from the data, once, by the rule the application writes with: rental + variant is `new`
 * -> wish, any other line with a variant -> piece. No row's `catalogue_product_variant_id` is touched. The
 * migration proves its own result - every line with a variant has a role, every line without one has none - and
 * throws instead of leaving a half-filled column. It reads nothing but `DB` and `Schema`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('order_items', 'variant_role')) {
            Schema::table('order_items', function (Blueprint $table): void {
                $table->string('variant_role', 16)->nullable()->after('catalogue_product_variant_id');
            });
        }

        DB::statement(<<<'SQL'
            UPDATE order_items i
            JOIN catalogue_product_variants v ON v.id = i.catalogue_product_variant_id
            SET i.variant_role = CASE WHEN i.kind = 'rental' AND v.`condition` = 'new' THEN 'wish' ELSE 'piece' END
        SQL);

        $withVariant = DB::table('order_items')->whereNotNull('catalogue_product_variant_id')->count();
        $withRole = DB::table('order_items')->whereNotNull('variant_role')->count();
        $roleWithoutVariant = DB::table('order_items')->whereNull('catalogue_product_variant_id')->whereNotNull('variant_role')->count();
        if ($withVariant !== $withRole || $roleWithoutVariant !== 0) {
            throw new RuntimeException("P-542: {$withVariant} line(s) have a variant but {$withRole} have a role ({$roleWithoutVariant} role(s) without a variant); the history was not filled completely.");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_items', 'variant_role')) {
            Schema::table('order_items', function (Blueprint $table): void {
                $table->dropColumn('variant_role');
            });
        }
    }
};
