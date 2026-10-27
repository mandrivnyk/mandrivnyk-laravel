<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Legacy\Etl\VanishedFromSource;
use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Etl\VariantImportSummary;
use App\Modules\Rental\Etl\VariantReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/E-06-product-variants-etl.md. Requires the `legacy` compose
 * profile up: `docker compose --profile legacy up -d --wait legacy-db`,
 * stopped again after. Requires `rental:catalogue:import` to have run
 * already (variants attach to existing `catalogue_products` rows by
 * `legacy_id`) and the `storage` location to exist (`LocationSeeder`).
 */
class RentalCatalogueVariantsImportCommand extends Command
{
    protected $signature = 'rental:catalogue:variants:import
        {--verify : Run rental:catalogue:variants:verify immediately after importing}
        {--prune-stale : Remove variants and suppliers the source no longer has (P-331, P-418; only when nothing refers to them)}';

    protected $description = 'Import product variants, suppliers and stock from the legacy prokat database';

    public function __construct(
        private readonly VariantImporter $importer,
        private readonly VariantReconciler $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing product variants from legacy-db (prokat)...');

        $summary = $this->importer->import((bool) $this->option('prune-stale'));

        $this->components->info('Suppliers: '.$summary->suppliersImported);
        $this->components->info('Variants: '.$summary->variantsImported
            .' (ru translations: '.$summary->variantTranslationsRu
            .', uk translations: '.$summary->variantTranslationsUk.')');
        if ($summary->syncedStocksOverwritten > 0) {
            $this->components->warn($summary->syncedStocksOverwritten.' варіантів мали залишок від прогонів синхронізації; перезаписано з легасі. '
                .'Повторна синхронізація (suppliers:sync:apply) — крок ПІСЛЯ відновлення.');
        } else {
            $this->components->info('Залишків від прогонів синхронізації перезаписано: 0');
        }
        $this->components->info('Supplier stock rows: '.$summary->supplierStockRowsImported
            .' (warehouse rows no supplier claimed, left behind: '.$summary->warehouseRowsWithoutSupplier.')');
        $this->components->info('Main variants linked: '.$summary->mainVariantsLinked
            .' (dangling sku_id, legacy_id: '.($summary->mainVariantsDangling === [] ? '-' : implode(', ', $summary->mainVariantsDangling)).')');

        $exit = $this->reportVanished($summary);
        if ($this->reportVanishedSuppliers($summary) !== self::SUCCESS) {
            $exit = self::FAILURE;
        }

        if (! $this->option('verify')) {
            return $exit;
        }

        $this->newLine();
        $this->components->info('Running rental:catalogue:variants:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? $exit : self::FAILURE;
    }

    /**
     * P-331, the rule in {@see VanishedFromSource}: a vanished variant is named every run, and the run
     * ends red while any is left, because "the import did not remove it" must not look like success.
     */
    private function reportVanished(VariantImportSummary $summary): int
    {
        if ($summary->vanishedVariants === []) {
            $this->components->info('Variants no longer in the source: 0');

            return self::SUCCESS;
        }

        $this->components->warn(VanishedFromSource::line('Variants no longer in the source (shop_product_skus.id)', $summary->vanishedVariants));
        $this->line(sprintf(
            '  on %d products, %d of them published (a buyer sees these variants on the product page)',
            $summary->vanishedVariantProducts, $summary->vanishedVariantPublishedProducts,
        ));
        $this->line(sprintf('  removed by this run: %d', $summary->vanishedVariantsPruned));

        foreach ($summary->vanishedVariantsBlocked as $legacyId => $tables) {
            $this->line(sprintf('  kept, held by %s: legacy_id %d', implode(', ', $tables), $legacyId));
        }

        if ($summary->vanishedVariantsRemaining() === 0) {
            return self::SUCCESS;
        }

        $this->components->error($this->option('prune-stale')
            ? sprintf('%d variants the source no longer has are held by other rows (listed above) and stay: a person decides.', $summary->vanishedVariantsRemaining())
            : sprintf(
                '%d variants the source no longer has are still in our table. Removing them changes what the product pages show: '.
                'the owner decides; then run with --prune-stale.',
                $summary->vanishedVariantsRemaining(),
            ));

        return self::FAILURE;
    }

    /**
     * P-418, the same rule for suppliers: named by legacy_id every run, red while any is left, and a
     * removal is said aloud with the name, never done quietly.
     */
    private function reportVanishedSuppliers(VariantImportSummary $summary): int
    {
        if ($summary->vanishedSuppliers === []) {
            $this->components->info('Suppliers no longer in the source: 0');

            return self::SUCCESS;
        }

        $this->components->warn(VanishedFromSource::line('Suppliers no longer in the source (shop_stocksync_supplier.id)', $summary->vanishedSuppliers));
        $this->line(sprintf('  removed by this run: %d', $summary->vanishedSuppliersPruned));

        foreach ($summary->vanishedSuppliersPrunedNames as $legacyId => $name) {
            $this->line(sprintf('  removed: legacy_id %d (%s)', $legacyId, $name));
        }
        foreach ($summary->vanishedSuppliersBlocked as $legacyId => $tables) {
            $this->line(sprintf('  kept, held by %s: legacy_id %d', implode(', ', $tables), $legacyId));
        }

        if ($summary->vanishedSuppliersRemaining() === 0) {
            return self::SUCCESS;
        }

        $this->components->error($this->option('prune-stale')
            ? sprintf('%d suppliers the source no longer has are held by other rows (listed above) and stay: a person decides.', $summary->vanishedSuppliersRemaining())
            : sprintf('%d suppliers the source no longer has are still in our table; run with --prune-stale to remove the ones nothing refers to.', $summary->vanishedSuppliersRemaining()));

        return self::FAILURE;
    }
}
