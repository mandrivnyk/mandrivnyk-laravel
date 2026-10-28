<?php

use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-448: the name of the THING, beside the name of the PAGE. `name` of a product translation is the rental name of the
 * page ("Оренда чохла для сноуборду ...", "Маска дитяча на прокат ...": `shop_prokat.prokat_name`, and for uk
 * `mylang` `prokat_name`) - it is written that way on purpose and `h1` and `<title>` follow it. Legacy keeps the plain
 * name of the item apart (`shop_product.name`, and `mylang` `name` for uk); production prints THAT in `og:title`, and a
 * line of a second-hand sale must read it too. Nullable: a product made by hand, or a language legacy has no plain name
 * in, has none, and the readers name their stand-in ({@see CatalogueProduct::itemName()}).
 *
 * No data is moved here: `rental:catalogue:import` fills the column (a migration does not read live code or legacy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_product_translations', function (Blueprint $table) {
            $table->string('item_name')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_product_translations', function (Blueprint $table) {
            $table->dropColumn('item_name');
        });
    }
};
