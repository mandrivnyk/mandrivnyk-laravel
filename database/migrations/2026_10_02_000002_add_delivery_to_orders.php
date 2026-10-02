<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-70 (docs/tasks/P-70-order-delivery.md): delivery becomes part of the
 * order. Legacy wrote the chosen Nova Poshta branch into the CONTACT's address
 * fields, so the next order of the same client overwrote it; here it lives on
 * the order and records what was true when the order was placed.
 *
 * Five nullable columns, all plain text: no reference to any Nova Poshta
 * directory (it changes and branches close; a key would show a stranger's
 * place in a year) and no `enum` (CLAUDE.md, the value list lives in PHP).
 * Nullable because for the 1 707 migrated orders there is no source: legacy
 * never stored delivery per order. Nothing is backfilled, and in particular
 * nothing is copied from `clients.np_branch`, which describes the client's
 * last address, not this order.
 *
 * down(): drops the columns. Unlike the nullable-key migrations this is a
 * pure addition, so rolling back loses only delivery facts entered after
 * this card; it is the point of a rollback, and no row of history is lost.
 * Each step is guarded so a re-run after a half-applied attempt is harmless
 * (MariaDB DDL is not transactional).
 */
return new class extends Migration
{
    private const COLUMNS = [
        'delivery_method', 'delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_address',
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('orders', $column)) {
                continue;
            }
            Schema::table('orders', function (Blueprint $table) use ($column) {
                match ($column) {
                    'delivery_method' => $table->string($column, 16)->nullable()->after('shipping_amount'),
                    'delivery_city' => $table->string($column)->nullable()->after('delivery_method'),
                    'delivery_branch_name' => $table->string($column)->nullable()->after('delivery_city'),
                    'delivery_branch_address' => $table->string($column, 500)->nullable()->after('delivery_branch_name'),
                    'delivery_address' => $table->string($column, 500)->nullable()->after('delivery_branch_address'),
                };
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::COLUMNS) as $column) {
            if (! Schema::hasColumn('orders', $column)) {
                continue;
            }
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn($column));
        }
    }
};
