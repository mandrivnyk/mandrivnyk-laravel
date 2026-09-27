<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-35-schema-tidy.md, items 1 and 2 together;
 * docs/migration/10-legacy-audit.md, "Що можна покращити структурно":
 * "`varchar(255)` за замовчуванням там, де домен маленький:
 * ... `catalogue_category_translations.locale` (у варіантів уже
 * `varchar(5)` — наші власні таблиці перекладів розходяться між собою)".
 *
 * `catalogue_category_translations.locale` and
 * `catalogue_product_translations.locale` were created (as
 * `rental_category_translations`/`rental_product_translations`, P-04) as
 * plain `$table->string('locale')` — `varchar(255)`, Laravel's default —
 * before any other translations table existed to compare against. Every
 * translations table added since (`catalogue_variant_translations`,
 * P-14; `catalogue_product_type_translations`, `catalogue_attribute_translations`,
 * `catalogue_attribute_value_option_translations`, all P-31) declares
 * `$table->string('locale', 5)` — enough for a full BCP 47 tag like
 * `uk-UA`, not just the two-letter codes this schema actually stores
 * (`uk`/`ru`, confirmed against the dev database's 131 + 382 rows before
 * writing this migration: `SELECT DISTINCT locale` returns only `uk` and
 * `ru` on both tables). Narrowing these two to match closes both gaps at
 * once: the column now documents "this holds a locale code", and every
 * translations table in the schema agrees on what that means.
 *
 * `MODIFY COLUMN ... VARCHAR(5)` is a type-narrowing `ALTER TABLE`, which
 * rewrites the column in place; it does not touch row count or the
 * `locale` values themselves (both fit in 5 characters with room to
 * spare). `down()` widens back to the framework default,
 * `VARCHAR(255) NULL DEFAULT NULL`... no — `locale` is `NOT NULL` in both
 * `up()` and `down()`: only the width changes, never nullability.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_category_translations', function (Blueprint $table) {
            $table->string('locale', 5)->change();
        });

        Schema::table('catalogue_product_translations', function (Blueprint $table) {
            $table->string('locale', 5)->change();
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_category_translations', function (Blueprint $table) {
            $table->string('locale')->change();
        });

        Schema::table('catalogue_product_translations', function (Blueprint $table) {
            $table->string('locale')->change();
        });
    }
};
