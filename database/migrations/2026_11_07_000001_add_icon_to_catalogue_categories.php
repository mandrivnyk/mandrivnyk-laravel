<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-632 (the owner, 07.11): `catalogue_categories.icon` - the sign a section wears beside its name in the
 * side catalogue of the solar theme. It holds the ID of a symbol in the sprite, never a file: the drawings
 * are an asset of the design and are the same for everyone, and what a section may choose is WHICH of them.
 *
 * On the category and not on its translation, unlike `short_name` (P-620): a name differs between languages
 * and a tent does not.
 *
 * `varchar(32)` by the convention for internal codes, which this is; NULL means nobody has chosen one, and
 * then the row is the text it has always been.
 *
 * Self-contained, reads no application code (P-99): the list of ids lives in `CategoryIcons`, and this
 * migration deliberately does not look at it - a column that validated against today's list would refuse
 * tomorrow's data on a fresh base in a year.
 *
 * down(): drops the column, and refuses while any section holds a sign somebody chose, naming the number -
 * the same stance as P-620 and P-110.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('catalogue_categories', 'icon')) {
            return;
        }

        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->string('icon', 32)->nullable()->after('slug');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('catalogue_categories', 'icon')) {
            return;
        }

        $chosen = DB::table('catalogue_categories')->whereNotNull('icon')->count();
        if ($chosen > 0) {
            throw new RuntimeException(
                "P-632: cannot roll back, {$chosen} categories have an icon chosen by a person. "
                .'Dropping the column would lose that choice; clear the icons first if that is meant.'
            );
        }

        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->dropColumn('icon');
        });
    }
};
