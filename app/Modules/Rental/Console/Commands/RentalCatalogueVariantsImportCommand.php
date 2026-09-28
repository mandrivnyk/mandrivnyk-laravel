<?php

namespace App\Modules\Rental\Console\Commands;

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
        {--verify : Run rental:catalogue:variants:verify immediately after importing}';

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

        $summary = $this->importer->import();

        $this->components->info('Suppliers: '.$summary->suppliersImported);
        $this->components->info('Variants: '.$summary->variantsImported
            .' (ru translations: '.$summary->variantTranslationsRu
            .', uk translations: '.$summary->variantTranslationsUk.')');
        $this->components->info('Supplier stock rows: '.$summary->supplierStockRowsImported
            .' (warehouse rows no supplier claimed, left behind: '.$summary->warehouseRowsWithoutSupplier.')');
        $this->components->info('Main variants linked: '.$summary->mainVariantsLinked
            .' (dangling sku_id, legacy_id: '.($summary->mainVariantsDangling === [] ? '-' : implode(', ', $summary->mainVariantsDangling)).')');

        if (! $this->option('verify')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info('Running rental:catalogue:variants:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }
}
