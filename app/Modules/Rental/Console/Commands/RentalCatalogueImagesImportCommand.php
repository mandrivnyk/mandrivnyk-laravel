<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\ImageImporter;
use App\Modules\Rental\Etl\ImageReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/E-07-product-images-etl.md. Requires the `legacy` compose
 * profile up: `docker compose --profile legacy up -d --wait legacy-db`,
 * stopped again after. Requires `rental:catalogue:import` to have run
 * already (images attach to existing `catalogue_products` rows by
 * `legacy_id`), and `rental:catalogue:variants:import` for the variant
 * pivot (`catalogue_product_variants.legacy_id`).
 */
class RentalCatalogueImagesImportCommand extends Command
{
    protected $signature = 'rental:catalogue:images:import
        {--verify : Run rental:catalogue:images:verify immediately after importing}';

    protected $description = 'Import product image files and galleries from the legacy prokat database and wa-data/protected';

    public function __construct(
        private readonly ImageImporter $importer,
        private readonly ImageReconciler $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing product images from legacy-db (prokat) and wa-data/protected...');

        $summary = $this->importer->import();

        $this->components->info('Images: '.$summary->imagesImported
            .' (skipped, no file on disk: '.$summary->imagesSkippedNoFile.')');
        $this->components->info('Files: '.$summary->filesCopied.' copied, '.$summary->filesAlreadyPresent.' already present');
        $this->components->info('Derivatives generated: '.$summary->derivativesGenerated
            .' ('.$summary->imagesWithDerivativesAlreadyPresent.' images already had a full set)');
        $this->components->info('Variant links: '.$summary->variantLinksImported
            .' (skipped, target image has no file: '.$summary->variantLinksSkippedNoImage.')');

        if (! $this->option('verify')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info('Running rental:catalogue:images:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }
}
