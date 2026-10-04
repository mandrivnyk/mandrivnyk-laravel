<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-100-provisional-numbers.md: until the cutover an order of
     * ours has no number, because legacy still issues them (ADR 0029). The
     * column becomes nullable; the unique index stays (MariaDB allows many
     * NULLs in a unique index).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('number')->nullable()->change();
        });
    }

    /**
     * Fails by design while an order without a number exists: a number is not
     * invented to make the rollback pass.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('number')->nullable(false)->change();
        });
    }
};
