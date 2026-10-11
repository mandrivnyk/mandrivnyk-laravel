<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-221 (docs/tasks/P-221-every-own-order-says-by-phone.md): `orders.channel` and
 * `rental_bookings.channel` become NULLABLE. NULL means "not named": the channel is
 * a fact somebody tells us (site, phone, walk_in), and an order made without
 * naming it must not get a plausible one. Same decision as P-107 for
 * `fleet_units.acquired_at`: unknown is an answer, a guessed value is not.
 *
 * Only nullability changes: types stay (`varchar(16)` and `varchar(255)`), no
 * default, no row is touched (the imported ones keep their channel).
 * Self-contained, reads no application code (P-99).
 *
 * down(): NOT NULL cannot hold rows with no channel, and a placeholder is the
 * invention this card forbids, so down() REFUSES before touching the schema and
 * names the numbers.
 */
return new class extends Migration
{
    private const COLUMNS = ['orders' => 16, 'rental_bookings' => 255];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $length) {
            if ($this->isNullable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($length) {
                $t->string('channel', $length)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        $without = [];
        foreach (array_keys(self::COLUMNS) as $table) {
            $count = DB::table($table)->whereNull('channel')->count();
            if ($count > 0) {
                $without[] = "{$count} {$table} rows";
            }
        }
        if ($without !== []) {
            throw new RuntimeException(
                'P-221: cannot roll back, '.implode(' and ', $without).' have no channel (null). '
                .'NOT NULL cannot hold them, and a placeholder channel would claim a fact that is not known.'
            );
        }

        foreach (self::COLUMNS as $table => $length) {
            if (! $this->isNullable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($length) {
                $t->string('channel', $length)->nullable(false)->change();
            });
        }
    }

    private function isNullable(string $table): bool
    {
        return (bool) collect(Schema::getColumns($table))->firstWhere('name', 'channel')['nullable'];
    }
};
