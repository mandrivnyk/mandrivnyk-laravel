<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-107 (docs/tasks/P-107-tracked-or-counted.md): `fleet_units.acquired_at`
 * becomes NULLABLE. The gear was bought over eight years and most things have
 * no purchase date; a mandatory field would force today's date, and the first
 * question about the average age of the fleet would get an answer built from
 * invented numbers. NULL means "unknown".
 *
 * Only nullability changes: type stays date, no default. No rows are touched.
 * Self-contained, reads no application code (P-99).
 *
 * down(): NOT NULL cannot hold rows without a date, and a placeholder date is
 * the invention this card forbids, so down() REFUSES before touching the
 * schema and names the number of rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->isNullable()) {
            return;
        }

        Schema::table('fleet_units', function (Blueprint $table) {
            $table->date('acquired_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        $without = DB::table('fleet_units')->whereNull('acquired_at')->count();
        if ($without > 0) {
            throw new RuntimeException(
                "P-107: cannot roll back, {$without} fleet_units rows have no acquired_at (null). "
                .'NOT NULL cannot hold them, and a placeholder date would claim a purchase that is not known.'
            );
        }

        if (! $this->isNullable()) {
            return;
        }

        Schema::table('fleet_units', function (Blueprint $table) {
            $table->date('acquired_at')->nullable(false)->change();
        });
    }

    private function isNullable(): bool
    {
        return (bool) collect(Schema::getColumns('fleet_units'))
            ->firstWhere('name', 'acquired_at')['nullable'];
    }
};
