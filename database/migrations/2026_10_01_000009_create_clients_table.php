<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/clients-schema.md, "clients" (P-54).
     *
     * `phone_key` is indexed and deliberately NOT unique: 1 945 prokat
     * contacts carry a phone but only 1 633 distinct numbers (measured
     * 2026-10-01), so 312 share one. Merging lives in the ETL, not here.
     * It is nine digits wide, as the document says ("останні дев'ять").
     *
     * The document fixes the column list, not nullability. Everything a
     * legacy contact may lack is nullable (name 1 976 of 1 998, phone
     * 1 945 of 1 998 in prokat); only `source_site` is required.
     *
     * Deliberately absent: email, password/login, total_spent,
     * number_of_orders, legacy_id (client_legacy_links replaces it).
     */
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('phone')->nullable();
            $table->string('phone_key', 9)->nullable();
            $table->string('city')->nullable();
            $table->string('street')->nullable();
            $table->string('region')->nullable();
            $table->string('zip')->nullable();
            $table->string('country')->nullable();
            $table->string('np_branch')->nullable();
            $table->string('source_site', 16);
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->index('phone_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clients');
    }
};
