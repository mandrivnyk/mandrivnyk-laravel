<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-62: the three columns that waited for their tables become real foreign keys.
 *
 * They were bare on purpose (P-50): a key to a table that does not exist cannot
 * be created. The reason is gone, and with 1 707 orders and 3 788 bookings
 * (measured 2026-10-02) a bare column is no longer a formality.
 *
 * On delete, deliberately different:
 *  - orders.customer_id -> clients: RESTRICT. An order without a customer does
 *    not exist, so deleting a client who has orders is refused instead of
 *    wiping rental history by cascade.
 *  - rental_bookings.order_id -> orders: CASCADE. A booking without its order
 *    means nothing; deleting an order takes its bookings with it.
 *  - deposits.order_id -> orders: CASCADE. Same for the deposit.
 *
 * The columns already carry an index; MariaDB reuses it for the key, and
 * down() drops only the key, so the index stays exactly as it was (the P-35
 * lesson: an index that backs a key cannot be dropped as a separate step).
 *
 * A row that points nowhere stops the migration and is named; nothing is
 * repaired silently. Each step is guarded (MariaDB DDL is not transactional).
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string, 2: string}> table.column => [referenced table, on delete, constraint] */
    private const KEYS = [
        'orders.customer_id' => ['clients', 'restrict', 'orders_customer_id_foreign'],
        'rental_bookings.order_id' => ['orders', 'cascade', 'rental_bookings_order_id_foreign'],
        'deposits.order_id' => ['orders', 'cascade', 'deposits_order_id_foreign'],
    ];

    public function up(): void
    {
        foreach (self::KEYS as $path => [$referenced]) {
            [$table, $column] = explode('.', $path);
            $dangling = DB::table($table)
                ->leftJoin($referenced.' as r', 'r.id', '=', "{$table}.{$column}")
                ->whereNull('r.id')
                ->count();
            if ($dangling > 0) {
                throw new RuntimeException("{$dangling} row(s) of {$table}.{$column} point to nothing in {$referenced}; refusing to add the key.");
            }
        }

        foreach (self::KEYS as $path => [$referenced, $onDelete, $name]) {
            [$table, $column] = explode('.', $path);
            if ($this->hasKey($table, $name)) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($column, $referenced, $onDelete) {
                $blueprint->foreign($column)->references('id')->on($referenced)->onDelete($onDelete);
            });
        }
    }

    public function down(): void
    {
        foreach (self::KEYS as $path => [, , $name]) {
            [$table] = explode('.', $path);
            if ($this->hasKey($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign($name));
            }
        }
    }

    private function hasKey(string $table, string $name): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(fn ($fk) => $fk['name'] === $name);
    }
};
