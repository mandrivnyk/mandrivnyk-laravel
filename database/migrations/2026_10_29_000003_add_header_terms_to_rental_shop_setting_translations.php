<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-549: the lines of terms the header of the storefront says on every page (how it is brought, what is paid for), in
     * two languages, the owner's to change. The third line of the live site's header, where to pick up, is NOT here: the town has one source (the
     * address of the location `shop`, P-390), and a second copy of it in the settings would drift from the first. They live where the other two-language
     * text of the settings lives - next to the name, one row per locale.
     *
     * The name becomes nullable: a locale may now have a row for its terms before anybody has typed its name (the
     * Ukrainian one, which the settings never had a row for). An empty name still reads as "not typed"; there is no
     * fallback from one locale to another.
     *
     * The words are the live site's own (the owner's screenshots of 29.10); the Russian ones are the same sentences
     * translated, and are the owner's to correct on the settings screen. The values are written here, not read from
     * the code: this migration gives the same result on a fresh database a year from now.
     */
    public function up(): void
    {
        Schema::table('rental_shop_setting_translations', function (Blueprint $table) {
            $table->string('name')->nullable()->change();
            $table->string('terms_delivery')->nullable();
            $table->string('terms_payment')->nullable();
        });

        $terms = [
            'uk' => ['terms_delivery' => 'Доставка Новою Поштою', 'terms_payment' => 'Оплата тільки за дні прокату'],
            'ru' => ['terms_delivery' => 'Доставка Новой Почтой', 'terms_payment' => 'Оплата только за дни проката'],
        ];

        foreach (DB::table('rental_shop_settings')->pluck('id') as $settingId) {
            foreach ($terms as $locale => $words) {
                $where = ['rental_shop_setting_id' => $settingId, 'locale' => $locale];
                if (DB::table('rental_shop_setting_translations')->where($where)->exists()) {
                    DB::table('rental_shop_setting_translations')->where($where)->update($words);
                } else {
                    DB::table('rental_shop_setting_translations')->insert($where + $words + ['name' => null, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        // A row that exists only for its terms has no name, and the old column cannot hold that.
        DB::table('rental_shop_setting_translations')->whereNull('name')->delete();

        Schema::table('rental_shop_setting_translations', function (Blueprint $table) {
            $table->dropColumn(['terms_delivery', 'terms_payment']);
        });
        Schema::table('rental_shop_setting_translations', function (Blueprint $table) {
            $table->string('name')->nullable(false)->change();
        });
    }
};
