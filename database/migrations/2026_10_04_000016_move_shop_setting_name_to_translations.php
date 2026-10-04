<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-108-settings-two-languages.md: the rental name is shown on a
     * bilingual storefront (ADR 0009), so it is kept per locale, the way the
     * catalogue keeps its names. The other four settings stay one value each.
     *
     * The value that exists is the one carried over from legacy, where the
     * storefront had a single language and the text is Russian, so it goes to
     * `ru`. It is taken from the column itself, not from a literal: a literal
     * would overwrite a name the owner had already edited. `uk` gets no row at
     * all: it is neither translated nor copied from `ru`, the owner types it.
     * `locale` is varchar(5), no enum.
     */
    public function up(): void
    {
        Schema::create('rental_shop_setting_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_shop_setting_id')->constrained('rental_shop_settings')->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('name');
            $table->timestamps();

            $table->unique(['rental_shop_setting_id', 'locale'], 'rental_shop_setting_translations_unique');
        });

        foreach (DB::table('rental_shop_settings')->get(['id', 'name']) as $row) {
            DB::table('rental_shop_setting_translations')->insert([
                'rental_shop_setting_id' => $row->id,
                'locale' => 'ru',
                'name' => $row->name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->dropColumn('name');
        });
    }

    /**
     * The single name goes back from `ru` (the language it was born in; `uk`
     * when only that exists, empty when neither does). The Ukrainian name is
     * lost on the way down when a Russian one exists: the old schema has no place for it.
     */
    public function down(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->string('name')->nullable()->after('id');
        });

        foreach (DB::table('rental_shop_settings')->pluck('id') as $id) {
            $names = DB::table('rental_shop_setting_translations')
                ->where('rental_shop_setting_id', $id)->pluck('name', 'locale');

            DB::table('rental_shop_settings')->where('id', $id)->update([
                'name' => $names['ru'] ?? $names['uk'] ?? '',
            ]);
        }

        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->string('name')->nullable(false)->change();
        });

        Schema::dropIfExists('rental_shop_setting_translations');
    }
};
