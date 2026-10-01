<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/clients-schema.md, "client_legacy_links" (P-54).
     *
     * A merged client has two rows here. UNIQUE (source, legacy_contact_id)
     * is what makes the future ETL idempotent: one legacy contact is never
     * carried over twice.
     */
    public function up(): void
    {
        Schema::create('client_legacy_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients');
            $table->string('source', 16);
            $table->unsignedBigInteger('legacy_contact_id');

            $table->unique(['source', 'legacy_contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_legacy_links');
    }
};
