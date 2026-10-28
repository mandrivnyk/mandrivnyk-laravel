<?php

use App\Modules\Suppliers\Enums\StockSyncSource;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-485: the supplier profile of the stock sync, carried over from the legacy plugin's own schema
 * (`legacy/prokat/wa-apps/shop/plugins/stocksync/lib/config/db.php`, `shop_stocksync_supplier`) rather
 * than invented here: that table has been running for years and survived a port from Java.
 *
 * Four things are deliberately NOT one-to-one, and each is a decision, not a drift:
 *
 * - `stock_id` is GONE. In Shop-Script it points at one of several warehouses (`shop_stock`); we keep
 *   one stock per variant (P-483), so the column would mean nothing here - and a column that means
 *   nothing is read a year later as if it did.
 * - the serialised `text` columns (`column_map`, `brands`, `variant_rules`, `auth_extra`) become `json`:
 *   the legacy stores PHP-serialised arrays in them, and JSON is the same structure in a form the
 *   database can read, validate and index. Nothing of the content changes.
 * - `create_datetime` / `edit_datetime` become `timestamps()`, the project's own pair, because every
 *   other table here has them and two spellings of "when was this touched" is the drift to avoid.
 * - the short code columns are `varchar(16)` by the project's convention (CLAUDE.md), which is what
 *   the legacy already used for them; `enum` is never used, the closed set lives in PHP enums
 *   ({@see StockSyncSource} and its neighbours).
 *
 * `auth_password` holds a LIVE credential of a third party. The column is `text` and the model casts it
 * `encrypted` ({@see StockSyncSupplier}), so what lies in the database is
 * ciphertext; it is never printed in a report, a log or a run's error.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_sync_suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name')->default('');
            $table->boolean('is_enabled')->default(true);
            $table->unsignedInteger('sort')->default(0);

            $table->string('source_type', 16)->default('upload');
            $table->string('source_path')->default('');
            $table->string('source_url')->default('');
            // The supplier's own XML feed with photos and variant descriptions (Gorgany's b2b.xml and the like),
            // fetched with the same credentials as the stock file - the legacy's comment, kept.
            $table->string('media_url')->default('');

            $table->string('auth_type', 16)->default('none');
            $table->string('auth_login')->default('');
            $table->text('auth_password')->nullable();
            $table->string('auth_url')->default('');
            $table->json('auth_extra')->nullable();

            $table->unsignedInteger('sheet_index')->default(0);
            $table->unsignedInteger('skip_rows')->default(0);
            $table->json('column_map')->nullable();
            $table->json('brands')->nullable();
            $table->json('variant_rules')->nullable();

            $table->decimal('price_multiplier', 15, 6)->default(1);
            $table->unsignedInteger('price_round')->default(0);
            $table->unsignedInteger('default_quantity')->default(0);
            $table->boolean('update_price')->default(true);
            $table->boolean('update_stock')->default(true);
            $table->boolean('zero_missing')->default(true);

            $table->boolean('used_update')->default(true);
            $table->decimal('used_multiplier', 15, 6)->default(0.7);
            $table->unsignedInteger('used_round')->default(100);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_sync_suppliers');
    }
};
