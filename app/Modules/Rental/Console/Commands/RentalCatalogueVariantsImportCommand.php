<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Legacy\Etl\VanishedFromSource;
use App\Modules\Rental\Etl\VariantImporter;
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
        {--prune-stale : Remove variants whose SKU the source no longer has (P-331; only when nothing refers to them)}';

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
        $this->components->info('Supplier stock rows: '.$summary->supplierStockRowsImported
            .' (warehouse rows no supplier claimed, left behind: '.$summary->warehouseRowsWithoutSupplier.')');
        $this->components->info('Main variants linked: '.$summary->mainVariantsLinked
            .' (dangling sku_id, legacy_id: '.($summary->mainVariantsDangling === [] ? '-' : implode(', ', $summary->mainVariantsDangling)).')');

        $exit = $this->reportVanished($summary);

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
    private function reportVanished(\App\Modules\Rental\Etl\VariantImportSummary $summary): int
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
}
