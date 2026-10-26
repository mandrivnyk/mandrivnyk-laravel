<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\LegacyCatalogueRepository;
use App\Modules\Rental\Etl\LegacyImageRepository;
use App\Modules\Rental\Etl\LegacyVariantRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-46: the selection rule lives in SQL (`LegacyRentalScope`), so it is
 * exercised against real queries — on an in-memory SQLite stand-in for the
 * legacy `legacy_prokat` connection, never the real legacy database.
 *
 * Four products, one per cell of (enabled, status):
 *   1 rented + published, 2 rented + hidden, 3 sold only (canister: enabled 0,
 *   status 1), 4 neither (enabled 0, status 0) — only 4 must disappear, from
 *   every query that is scoped to "the rental products", not just the list.
 */
class LegacyRentalScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.legacy_prokat' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('legacy_prokat');
        $schema = Schema::connection('legacy_prokat');

        $schema->create('shop_prokat', function (Blueprint $t) {
            $t->integer('id');
            $t->integer('product_id');
            $t->integer('enabled');
            foreach (['prokat_name', 'prokat_description', 'prokat_extra_info'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['deposit_price', 'minimum_rental_days_override', 'weekend_mode', 'maximum_quantity', 'buffer_days', 'price_next'] as $c) {
                $t->integer($c)->default(0);
            }
            for ($i = 1; $i <= 14; $i++) {
                $t->integer("price_{$i}")->default(0);
            }
        });
        $schema->create('shop_product', function (Blueprint $t) {
            $t->integer('id');
            $t->integer('category_id')->nullable();
            $t->string('url')->nullable();
            $t->string('name')->nullable();
            $t->string('description')->nullable();
            $t->string('summary')->nullable();
            $t->integer('status');
            $t->integer('price')->default(0);
            $t->string('video_url')->nullable();
            $t->string('meta_title')->nullable();
            $t->text('meta_description')->nullable();
            $t->integer('sku_id')->nullable();
        });
        $schema->create('shop_product_skus', function (Blueprint $t) {
            $t->integer('id');
            $t->integer('product_id');
            $t->string('name')->nullable();
            $t->string('sku')->nullable();
            $t->string('scanbarcode_barcode')->nullable();
            $t->integer('price')->default(0);
            $t->integer('count')->nullable();
            $t->integer('available')->default(1);
            $t->integer('sort')->default(0);
            $t->integer('image_id')->nullable();
        });
        $schema->create('shop_category_products', function (Blueprint $t) {
            $t->integer('product_id');
            $t->integer('category_id');
            $t->integer('sort')->default(0);
        });
        $schema->create('shop_product_stocks', function (Blueprint $t) {
            $t->integer('sku_id');
            $t->integer('stock_id');
            $t->integer('count');
        });
        $schema->create('shop_product_images', function (Blueprint $t) {
            $t->integer('id');
            $t->integer('product_id');
            $t->integer('sort')->default(0);
            $t->integer('width')->default(1);
            $t->integer('height')->default(1);
            $t->integer('size')->default(1);
            $t->string('filename')->nullable();
            $t->string('original_filename')->nullable();
            $t->string('ext')->nullable();
        });

        $conn = DB::connection('legacy_prokat');
        foreach ([[1, 1, 1], [2, 1, 0], [3, 0, 1], [4, 0, 0]] as [$id, $enabled, $status]) {
            $conn->table('shop_prokat')->insert(['id' => 900 + $id, 'product_id' => $id, 'enabled' => $enabled]);
            $conn->table('shop_product')->insert(['id' => $id, 'category_id' => 7, 'url' => "p{$id}", 'status' => $status, 'sku_id' => 10 + $id]);
            $conn->table('shop_product_skus')->insert(['id' => 10 + $id, 'product_id' => $id, 'sku' => "S{$id}", 'image_id' => 20 + $id]);
            $conn->table('shop_category_products')->insert(['product_id' => $id, 'category_id' => 7]);
            $conn->table('shop_product_stocks')->insert([
                ['sku_id' => 10 + $id, 'stock_id' => 1, 'count' => 1],
                ['sku_id' => 10 + $id, 'stock_id' => 2, 'count' => 1],
            ]);
            $conn->table('shop_product_images')->insert(['id' => 20 + $id, 'product_id' => $id]);
        }
    }

    public function test_only_the_product_that_is_neither_rented_nor_published_is_left_out_of_the_products(): void
    {
        $ids = (new LegacyCatalogueRepository)->products()->pluck('product_id')->map(fn ($v) => (int) $v)->all();

        $this->assertSame([1, 2, 3], $ids);
    }

    public function test_every_query_scoped_to_the_rental_products_agrees_on_the_same_set(): void
    {
        $catalogue = new LegacyCatalogueRepository;
        $variants = new LegacyVariantRepository;
        $images = new LegacyImageRepository;

        $this->assertSame([1, 2, 3], $catalogue->productCategoryLinks()->pluck('product_id')->map(fn ($v) => (int) $v)->sort()->values()->all());
        $this->assertSame([1, 2, 3], collect(array_keys($catalogue->productSkuCodes()))->sort()->values()->all());
        $this->assertSame([1, 2, 3], collect(array_keys($catalogue->productUsedPriceSkus()))->sort()->values()->all());
        $this->assertSame([1, 2, 3], $variants->variants()->pluck('product_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([11, 12, 13], $variants->shopStockRows()->pluck('sku_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([11, 12, 13], $variants->warehouseStockRows()->pluck('sku_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([1, 2, 3], array_keys($variants->mainSkuIds()));
        $this->assertSame([1, 2, 3], $images->images()->pluck('product_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([11, 12, 13], $images->variantImageLinks()->pluck('sku_id')->map(fn ($v) => (int) $v)->all());
    }
}
