<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-63, docs/architecture/order-schema.md ("подія — це дія, а перехід — її
 * необов'язкова частина"): an event is an action, and the transition is an
 * optional part of it.
 *
 *  - `type`            varchar(16) NOT NULL: what happened (`create`, `process`, ...);
 *  - `to_status`       becomes nullable;
 *  - `legacy_id`       unique, nullable: `shop_order_log.id`;
 *  - `legacy_actor_id` nullable, indexed: `wa_contact.id` of a legacy employee;
 *  - CHECK             `from_status IS NOT NULL` implies `to_status IS NOT NULL`.
 *
 * The rows that exist are the creation events P-59 wrote (one per order,
 * `returned` because the old schema demanded a `to_status`). The migration
 * refuses to touch anything else: a row that is not exactly that event means
 * the table is not in the state this card measured, and nothing is adjusted
 * to fit. They become `type = 'create'` with `to_status = 'request'`
 * (legacy says `'' -> new`); their `legacy_id` is filled by `orders:import`,
 * which has the legacy rows.
 *
 * The guard names the marker note on purpose (P-75): at this point in history
 * `legacy_id` does not exist yet, and the marker is the only thing that tells a
 * P-59 row from a foreign one. The later migration `clear_legacy_import_note`
 * removes the marker from the data; this guard describes the table as it was.
 *
 * MariaDB DDL is not transactional, so each step is guarded and a half-run
 * can be run again. down() restores the old shape: events the old schema
 * cannot hold (any type but `create`) are deleted, they are re-importable
 * from legacy; creation events get `returned` back.
 */
return new class extends Migration
{
    private const CHECK = 'order_events_transition_has_target';

    public function up(): void
    {
        if (! Schema::hasColumn('order_events', 'type')) {
            $foreign = DB::table('order_events')->where(
                fn ($q) => $q->whereNotNull('actor_id')->orWhereNotNull('from_status')->orWhere('to_status', '<>', 'returned')->orWhere('note', '<>', 'legacy_import')->orWhereNull('note')
            )->count();
            if ($foreign > 0) {
                throw new RuntimeException("{$foreign} row(s) of order_events are not P-59 creation events (no actor, no from_status, to_status returned, note legacy_import); refusing to relabel them.");
            }

            Schema::table('order_events', function (Blueprint $table) {
                $table->string('type', 16)->nullable()->after('order_id');
            });
        }

        DB::table('order_events')->whereNull('type')->update(['type' => 'create', 'to_status' => 'request']);

        Schema::table('order_events', function (Blueprint $table) {
            $table->string('type', 16)->nullable(false)->change();
            $table->string('to_status', 16)->nullable()->change();
        });

        if (! Schema::hasColumn('order_events', 'legacy_id')) {
            Schema::table('order_events', function (Blueprint $table) {
                $table->unsignedBigInteger('legacy_id')->nullable()->after('note');
                $table->unique('legacy_id');
            });
        }
        if (! Schema::hasColumn('order_events', 'legacy_actor_id')) {
            Schema::table('order_events', function (Blueprint $table) {
                $table->unsignedBigInteger('legacy_actor_id')->nullable()->after('legacy_id');
                $table->index('legacy_actor_id');
            });
        }

        if (! $this->hasCheck()) {
            DB::statement('ALTER TABLE order_events ADD CONSTRAINT '.self::CHECK.' CHECK (from_status IS NULL OR to_status IS NOT NULL)');
        }
    }

    public function down(): void
    {
        if ($this->hasCheck()) {
            DB::statement('ALTER TABLE order_events DROP CONSTRAINT '.self::CHECK);
        }

        if (Schema::hasColumn('order_events', 'type')) {
            DB::table('order_events')->where('type', '<>', 'create')->delete();
            DB::table('order_events')->where('type', 'create')->update(['to_status' => 'returned']);
        }
        DB::table('order_events')->whereNull('to_status')->delete();

        Schema::table('order_events', function (Blueprint $table) {
            $table->string('to_status', 16)->nullable(false)->change();
        });

        if (Schema::hasColumn('order_events', 'legacy_actor_id')) {
            Schema::table('order_events', function (Blueprint $table) {
                $table->dropIndex(['legacy_actor_id']);
                $table->dropColumn('legacy_actor_id');
            });
        }
        if (Schema::hasColumn('order_events', 'legacy_id')) {
            Schema::table('order_events', function (Blueprint $table) {
                $table->dropUnique(['legacy_id']);
                $table->dropColumn('legacy_id');
            });
        }
        if (Schema::hasColumn('order_events', 'type')) {
            Schema::table('order_events', fn (Blueprint $table) => $table->dropColumn('type'));
        }
    }

    private function hasCheck(): bool
    {
        return DB::table('information_schema.CHECK_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'order_events')
            ->where('CONSTRAINT_NAME', self::CHECK)
            ->exists();
    }
};
