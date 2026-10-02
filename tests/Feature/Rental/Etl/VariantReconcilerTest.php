<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Etl\VariantReconciler;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;

/**
 * docs/tasks/E-06-product-variants-etl.md, "Готово, коли": "звірка вміє
 * не зійтися". Runs entirely on the test database (`artisan test`), never
 * on dev — CLAUDE.md, "Писати в базу застосунку можна лише через тестову
 * базу."
 */
class VariantReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private function makeLocations(): void
    {
        Location::firstOrCreate(['code' => 'shop'], ['name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        Location::firstOrCreate(['code' => 'storage'], ['name' => 'Склад', 'role' => LocationRole::Storage, 'address' => '', 'is_active' => true]);
    }

    private function makeProduct(int $legacyId): CatalogueProduct
    {
        $category = CatalogueCategory::create(['sort' => $legacyId, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => "product-{$legacyId}",
            'is_rentable' => true,
            'max_quantity' => 1,
            'servicing_days' => 0,
            'legacy_id' => $legacyId,
        ]);
    }

    private function fixture(): FakeLegacyVariantSource
    {
        $this->makeLocations();
        $this->makeProduct(100);

        $source = new FakeLegacyVariantSource;
        $source->addVariant(id: 1000, productId: 100, name: 'Стан: б/в', sku: 'ART-1000', barcode: null, price: 3500.0, available: true, sort: 0);
        $source->addVariant(id: 1001, productId: 100, name: 'Стан: новий', sku: 'ART-1001', barcode: null, price: 5420.0, available: true, sort: 1);
        $source->addSupplier(1, 'own', 'Власний склад', true);

        return $source;
    }

    public function test_reconciliation_passes_on_a_correctly_imported_fixture(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        $report = (new VariantReconciler($source))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
    }

    /**
     * E-06, "Готово, коли": "звірка вміє не зійтися: спотвори ціну одного
     * варіанта й покажи, що вона це бачить." Naming the product came from
     * the derived-price cross-check, which P-15 removed together with the
     * columns it compared against. Test-database only, per CLAUDE.md.
     */
    public function test_reconciliation_catches_a_spoiled_variant_price(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        $variant = CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail();
        $variant->forceFill(['price' => '999.00'])->save();

        $report = (new VariantReconciler($source))->run();

        $this->assertFalse($report->ok);
        $mismatchLines = array_filter($report->lines, fn ($line) => str_contains($line, 'MISMATCH') && str_contains($line, 'price варіантів'));
        $this->assertNotEmpty($mismatchLines, "expected a MISMATCH line about 'сума price варіантів'; got:\n".implode("\n", $report->lines));
    }

    /**
     * The check above is passed by the sum alone: changing one price changes
     * it. A **swap** does not — two variants exchange prices and both the
     * count and the sum stay identical. Only the row-by-row comparison added
     * on review of `P-15` catches this, and it names the legacy ids.
     */
    public function test_reconciliation_catches_two_variants_with_swapped_prices(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        $used = CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail();
        $new = CatalogueProductVariant::where('legacy_id', 1001)->firstOrFail();

        $used->forceFill(['price' => '5420.00'])->save();
        $new->forceFill(['price' => '3500.00'])->save();

        $report = (new VariantReconciler($source))->run();

        $lines = implode("\n", $report->lines);

        $this->assertFalse($report->ok, "a price swap must not pass; got:\n".$lines);
        $this->assertStringContainsString('сума price варіантів, грн: legacy=8920.00 app=8920.00', $lines, 'the sum is deliberately unchanged — that is the whole point');
        $this->assertStringContainsString('price: значень збігається', $lines);
        $this->assertStringContainsString('1000, 1001', $lines, 'both offending legacy ids must be named');
    }

    /**
     * P-29, docs/tasks/P-29-variant-stock-reconciliation.md, "Готово, коли":
     * "звірка вміє не зійтися там, де мусить: прибери один варіант і покажи,
     * що вона це бачить і називає legacy_id." Removing a row from the test
     * database, never from dev (CLAUDE.md: dev data is read-only).
     *
     * The fixture also gives variant 1001 (the one *not* deleted) a
     * supplier-stock row, so this test shows both sides at once — the same
     * discipline `ImageReconcilerTest`'s negative tests use: the
     * variant-identity checks below go red, while
     * `catalogue_variant_supplier_stocks` — untouched by the deletion —
     * stays `[OK]`, proving the failure is specific, not a blanket break.
     */
    public function test_reconciliation_catches_a_removed_variant_and_names_its_legacy_id(): void
    {
        $source = $this->fixture();
        $source->addWarehouseStockRow(skuId: 1001, count: 5);
        $source->addWarehouseSupplierForSku(1001, 1);

        (new VariantImporter($source))->import();

        CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail()->delete();

        $report = (new VariantReconciler($source))->run();

        $this->assertFalse($report->ok, implode("\n", $report->lines));

        $countLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'catalogue_product_variants (COUNT)')
        );
        $this->assertNotNull($countLine);
        $this->assertStringContainsString('[MISMATCH]', $countLine);
        $this->assertStringContainsString('legacy=2', $countLine);
        $this->assertStringContainsString('app=1', $countLine);

        $namedLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'розбіжність, legacy_id') && str_contains($l, '1000')
        );
        $this->assertNotNull($namedLine, "expected a line naming legacy_id 1000; got:\n".implode("\n", $report->lines));

        $supplierLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'catalogue_variant_supplier_stocks (COUNT)')
        );
        $this->assertNotNull($supplierLine);
        $this->assertStringContainsString('[OK]', $supplierLine, 'supplier-stock checks must stay green — the deleted variant carried no supplier stock');
    }

    /**
     * docs/tasks/P-64-create-variant.md: a variant made by hand is not a
     * discrepancy. Every count, sum and per-locale name total is taken over
     * rows the ETL owns, so hand-made rows — with a price, an article, a
     * barcode and names in both locales, i.e. exactly what would shift each
     * of those totals — leave the reconciliation green, and are named by
     * number instead.
     */
    public function test_hand_made_variants_keep_the_reconciliation_green_and_are_counted_apart(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        $product = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        foreach ([['used', 'HAND-1', 3100], ['new', 'HAND-2', 4400]] as $i => [$condition, $article, $price]) {
            $variant = CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id,
                'condition' => $condition,
                'article' => $article,
                'barcode' => "48200000099{$i}",
                'price' => $price,
                'is_available' => true,
                'sort' => 10 + $i,
            ]);
            $variant->translations()->create(['locale' => 'ru', 'name' => "Цвет: ручной {$i}"]);
            $variant->translations()->create(['locale' => 'uk', 'name' => "Колір: ручний {$i}"]);
        }

        $report = (new VariantReconciler($source))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $this->assertNotNull(
            collect($report->lines)->first(fn (string $l) => str_contains($l, 'рядків поза ETL (legacy_id IS NULL), не звіряються: 2')),
            "the two hand-made rows must be named by number; got:\n".implode("\n", $report->lines)
        );
    }

    public function test_no_unowned_line_when_there_are_no_hand_made_variants(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        $report = (new VariantReconciler($source))->run();

        $this->assertTrue($report->ok);
        $this->assertNull(collect($report->lines)->first(fn (string $l) => str_contains($l, 'поза ETL')));
    }
}
