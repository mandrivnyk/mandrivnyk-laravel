<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Каталог".
     *
     * `parent_id` is nullable so a category can be a root of the tree; the
     * document does not annotate it explicitly, but a self-referencing tree
     * has no other way to represent a root (see the port report).
     */
    public function up(): void
    {
        Schema::create('rental_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('rental_categories')->nullOnDelete();
            $table->unsignedInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_categories');
    }
};
