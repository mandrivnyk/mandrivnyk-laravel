<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-58 (docs/tasks/P-58-booking-deposit-unknown.md): `rental_bookings.deposit_amount`
 * becomes NULLABLE so that imported history can say "unknown".
 *
 * null = unknown (legacy never stored the sum), 0 = no deposit was taken
 * (ADR 0014), > 0 = the sum. In legacy `deposit_price = 0` means "inherit the
 * default", so writing it as 0 would state something we do not know.
 *
 * Only nullability changes: type stays decimal(15,2), and there is no default,
 * so a writer has to name the value, and "not stated" can never silently turn
 * into 0. No rows are touched: relaxing NOT NULL needs no data step.
 *
 * up(): one step, guarded (MariaDB DDL is not transactional, a re-run must be
 * harmless).
 *
 * down(): NOT NULL cannot hold the unknown rows. The two ways out are both
 * lies or losses: turning null into 0 asserts "no deposit" (exactly what this
 * card forbids), and deleting the rows would delete bookings that
 * rental_booking_events and occupancies point at. So down() REFUSES, before
 * touching the schema, and names the number of rows in the message. Rolling
 * back is possible once those rows are removed or given a sum by a human.
 */
return new class extends Migration
{
    private const TABLE = 'rental_bookings';

    public function up(): void
    {
        if ($this->isNullable()) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->decimal('deposit_amount', 15, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        $unknown = DB::table(self::TABLE)->whereNull('deposit_amount')->count();
        if ($unknown > 0) {
            throw new RuntimeException(
                "P-58: cannot roll back, {$unknown} rental_bookings rows have an unknown (null) deposit_amount. "
                .'NOT NULL cannot hold them, and turning them into 0 would claim that no deposit was taken.'
            );
        }

        if (! $this->isNullable()) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->decimal('deposit_amount', 15, 2)->nullable(false)->change();
        });
    }

    private function isNullable(): bool
    {
        return (bool) collect(Schema::getColumns(self::TABLE))
            ->firstWhere('name', 'deposit_amount')['nullable'];
    }
};
