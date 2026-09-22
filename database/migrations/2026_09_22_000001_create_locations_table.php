<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Локації".
     *
     * `role` distinguishes pickup/return/sale locations (`customer`) from
     * storage-only ones (`storage`); availability rules differ by role
     * (ADR 0012). Stored as a string column with a PHP enum cast
     * (App\Modules\Rental\Enums\LocationRole), not a DB ENUM.
     */
    public function up(): void
    {
        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('role');
            $table->string('address');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('locations');
    }
};
