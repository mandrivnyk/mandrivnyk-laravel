<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-101 (docs/tasks/P-101-fleet-register.md): `fleet_units.size` becomes
 * NULLABLE. A jacket is told from another jacket by its size; a tent has none.
 * Measured 2026-10-04: of the 151 models that ever had a booking, 27 carry a
 * size (a size attribute or "Розмір" in a variant name; 10 on the narrow
 * reading) and 124 do not. With NOT NULL the form would force a made-up
 * "—" or "універсальний" into every tent: null means "this thing has no size".
 *
 * Only nullability changes: type stays varchar(255), no default. No rows are
 * touched. Self-contained, reads no application code (P-99).
 *
 * down(): NOT NULL cannot hold the rows without a size, and turning null into
 * a placeholder is the invention this card forbids, so down() REFUSES before
 * touching the schema and names the number of rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->isNullable()) {
            return;
        }

        Schema::table('fleet_units', function (Blueprint $table) {
            $table->string('size')->nullable()->change();
        });
    }

    public function down(): void
    {
        $without = DB::table('fleet_units')->whereNull('size')->count();
        if ($without > 0) {
            throw new RuntimeException(
                "P-101: cannot roll back, {$without} fleet_units rows have no size (null). "
                .'NOT NULL cannot hold them, and a placeholder would claim a size the thing does not have.'
            );
        }

        if (! $this->isNullable()) {
            return;
        }

        Schema::table('fleet_units', function (Blueprint $table) {
            $table->string('size')->nullable(false)->change();
        });
    }

    private function isNullable(): bool
    {
        return (bool) collect(Schema::getColumns('fleet_units'))
            ->firstWhere('name', 'size')['nullable'];
    }
};
