<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Etl\LegacyVariantSource;
use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Etl\VariantReconciler;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;

/**
 * P-331: a variant the source no longer has is named by legacy_id on every run, the run ends red,
 * and nothing is removed unless the owner's word (`--prune-stale`) is given and nothing holds it.
 * All data is invented.
 */
class VariantVanishedFromSourceTest extends TestCase
{
    use RefreshDatabase;

    private function product(int $legacyId, bool $published): CatalogueProduct
    {
        $category = CatalogueCategory::create(['sort' => $legacyId, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id, 'slug' => "p331-{$legacyId}", 'is_rentable' => true,
            'is_published' => $published, 'servicing_days' => 0, 'legacy_id' => $legacyId,
        ]);
    }

    /** Skus 1000, 1001 on published product 100; 1002 on unpublished product 101. */
    private function source(bool $withoutSku1001 = false, bool $withoutSku1002 = false): FakeLegacyVariantSource
    {
        $source = (new FakeLegacyVariantSource)
            ->addVariant(id: 1000, productId: 100, name: 'Новий', sku: 'A-1000', barcode: null, price: 100.0, available: true, sort: 0);
        $withoutSku1001 || $source->addVariant(id: 1001, productId: 100, name: 'Новий 2', sku: 'A-1001', barcode: null, price: 90.0, available: true, sort: 1);
        $withoutSku1002 || $source->addVariant(id: 1002, productId: 101, name: 'Новий', sku: 'A-1002', barcode: null, price: 50.0, available: true, sort: 0);
        $source->addMainSkuId(100, 1001);

        return $source;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->product(100, published: true);
        $this->product(101, published: false);
        (new VariantImporter($this->source()))->import();
    }

    public function test_a_default_run_names_the_vanished_variants_and_removes_nothing(): void
    {
        $summary = (new VariantImporter($this->source(withoutSku1001: true, withoutSku1002: true)))->import();

        $this->assertSame([1001, 1002], $summary->vanishedVariants);
        $this->assertSame(2, $summary->vanishedVariantProducts);
        $this->assertSame(1, $summary->vanishedVariantPublishedProducts, 'one of the two products is published: a buyer sees it');
        $this->assertSame(0, $summary->vanishedVariantsPruned);
        $this->assertSame(3, CatalogueProductVariant::count());
        $this->assertNull(CatalogueProduct::where('legacy_id', 100)->value('main_variant_id'), 'the main variant that vanished is not left as a dangling pointer');
    }

    public function test_nothing_vanished_means_an_empty_list(): void
    {
        $summary = (new VariantImporter($this->source()))->import();

        $this->assertSame([], $summary->vanishedVariants);
        $this->assertSame(0, $summary->vanishedVariantsRemaining());
    }

    public function test_prune_removes_the_free_ones_with_their_translations(): void
    {
        $summary = (new VariantImporter($this->source(withoutSku1001: true, withoutSku1002: true)))->import(pruneStale: true);

        $this->assertSame(2, $summary->vanishedVariantsPruned);
        $this->assertSame(0, $summary->vanishedVariantsRemaining());
        $this->assertSame([1000], CatalogueProductVariant::pluck('legacy_id')->all());
        $this->assertSame(1, CatalogueVariantTranslation::count(), 'the translations of removed variants went with them');
        $this->assertSame(2, CatalogueProduct::count(), 'products are never removed by the variants import');
    }

    public function test_prune_keeps_and_names_a_variant_an_order_line_points_at(): void
    {
        $variant = CatalogueProductVariant::where('legacy_id', 1001)->firstOrFail();
        DB::table('orders')->insert(['id' => 9001, 'number' => 9001, 'site' => 'prokat', 'customer_id' => $this->client(), 'status' => 'returned', 'channel' => 'site', 'currency' => 'UAH', 'total_amount' => 1, 'discount_amount' => 0, 'shipping_amount' => 0]);
        DB::table('order_items')->insert(['order_id' => 9001, 'catalogue_product_id' => $variant->catalogue_product_id, 'catalogue_product_variant_id' => $variant->id, 'kind' => 'sale', 'name_snapshot' => 'x', 'unit_price' => 1, 'quantity' => 1, 'total_price' => 1]);

        $summary = (new VariantImporter($this->source(withoutSku1001: true, withoutSku1002: true)))->import(pruneStale: true);

        $this->assertSame(1, $summary->vanishedVariantsPruned);
        $this->assertSame([1001 => ['order_items']], $summary->vanishedVariantsBlocked);
        $this->assertSame(1, $summary->vanishedVariantsRemaining());
        $this->assertSame(1, OrderItem::count());
        $this->assertNotNull(CatalogueProductVariant::where('legacy_id', 1001)->first());
    }

    public function test_the_command_ends_red_and_names_ids_until_the_owner_allows_pruning(): void
    {
        $this->app->instance(LegacyVariantSource::class, $this->source(withoutSku1001: true));

        $this->artisan('rental:catalogue:variants:import')
            ->expectsOutputToContain('Variants no longer in the source (shop_product_skus.id): 1, legacy_id: 1001')
            ->expectsOutputToContain('on 1 products, 1 of them published')
            ->assertFailed();
        $this->assertSame(3, CatalogueProductVariant::count());

        $this->artisan('rental:catalogue:variants:import', ['--prune-stale' => true])
            ->expectsOutputToContain('removed by this run: 1')
            ->assertSuccessful();
        $this->assertSame(2, CatalogueProductVariant::count());
    }

    public function test_the_command_is_quiet_and_green_when_nothing_vanished(): void
    {
        $this->app->instance(LegacyVariantSource::class, $this->source());

        $this->artisan('rental:catalogue:variants:import')
            ->expectsOutputToContain('Variants no longer in the source: 0')
            ->assertSuccessful();
    }

    public function test_the_reconciliation_names_the_vanished_variants(): void
    {
        $lines = (new VariantReconciler($this->source(withoutSku1001: true)))->run();
        $text = implode("\n", $lines->lines);

        $this->assertFalse($lines->ok);
        $this->assertStringContainsString('[MISMATCH] варіантів, яких уже немає в легасі (мають лишатися 0): legacy=0 app=1', $text);
        $this->assertStringContainsString('legacy_id: 1001', $text);
    }

    private function client(): int
    {
        return Client::create(['name' => 'Вигаданий', 'source_site' => ClientSource::Prokat])->id;
    }
}
