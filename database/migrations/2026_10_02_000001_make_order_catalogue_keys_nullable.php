<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner's decision of 2026-10-02, answering the blocker found by P-59: the
 * catalogue keys of an order position become NULLABLE.
 *
 *   order_items.catalogue_product_id          NOT NULL -> NULL
 *   order_items.catalogue_product_variant_id  NOT NULL -> NULL
 *   rental_bookings.catalogue_product_id      NOT NULL -> NULL
 *
 * Why: legacy lets an order item name a `sku_id` that is not in
 * `shop_product_skus` (no foreign key there), so some historical positions
 * cannot point at our catalogue. An order position is a fact about what a
 * person took; a hard key to the live catalogue wrongly assumes the catalogue
 * is eternal.
 *
 * What an empty key means: "the position refers to a product or variant that
 * is not in our catalogue". It is not data loss and not an error. The
 * historical trace is `order_items.name_snapshot`, which stays NOT NULL
 * precisely because it is now the only trace.
 *
 * Trace of a booking is TRANSITIVE. `rental_bookings` has no name of its own
 * (and none is added here: that is a separate decision the owner has not
 * made). The path is `order_items.rental_booking_id` -> booking, and the name
 * lies in that order item. A booking with an empty product is therefore not a
 * lost record: read its name through the order item that points at it.
 *
 * Only nullability changes. Types stay unsigned bigint, foreign keys keep
 * their targets and their ON DELETE RESTRICT, no defaults are added, so a
 * writer must name the key or state null explicitly. No rows are touched:
 * relaxing NOT NULL needs no data step.
 *
 * up(): three guarded steps, in this order (a re-run after a half-applied
 * attempt must be harmless, MariaDB DDL is not transactional):
 *   1. order_items.catalogue_product_id
 *   2. order_items.catalogue_product_variant_id
 *   3. rental_bookings.catalogue_product_id
 *
 * down(): NOT NULL cannot hold the empty keys. Both ways out lie or lose:
 * inventing a product id would assert a link to a product that was never
 * there, and deleting the rows would delete order history (and bookings that
 * events and occupancies point at). Same choice as P-58: down() REFUSES,
 * before touching the schema, and names the count per column. Rolling back is
 * possible once a human has removed such rows or given them a real key.
 * Otherwise it reverses the steps in the opposite order.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> table => columns, in the order of up() */
    private const COLUMNS = [
        'order_items' => ['catalogue_product_id', 'catalogue_product_variant_id'],
        'rental_bookings' => ['catalogue_product_id'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if ($this->isNullable($table, $column)) {
                    continue;
                }
                Schema::table($table, function (Blueprint $t) use ($column) {
                    $t->unsignedBigInteger($column)->nullable()->change();
                });
            }
        }
    }

    public function down(): void
    {
        $problems = [];
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $empty = DB::table($table)->whereNull($column)->count();
                if ($empty > 0) {
                    $problems[] = "{$empty} {$table} rows with empty {$column}";
                }
            }
        }
        if ($problems !== []) {
            throw new RuntimeException(
                'Cannot roll back the nullable catalogue keys: '.implode('; ', $problems).'. '
                .'NOT NULL cannot hold them; inventing a key would claim a link to a product that was never there, '
                .'and deleting the rows would delete order history.'
            );
        }

        foreach (array_reverse(self::COLUMNS, true) as $table => $columns) {
            foreach (array_reverse($columns) as $column) {
                if (! $this->isNullable($table, $column)) {
                    continue;
                }
                Schema::table($table, function (Blueprint $t) use ($column) {
                    $t->unsignedBigInteger($column)->nullable(false)->change();
                });
            }
        }
    }

    private function isNullable(string $table, string $column): bool
    {
        return (bool) collect(Schema::getColumns($table))->firstWhere('name', $column)['nullable'];
    }
};
