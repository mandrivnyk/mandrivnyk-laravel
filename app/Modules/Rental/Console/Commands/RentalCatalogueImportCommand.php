<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/E-01-rental-catalogue-etl.md. Requires the `legacy` compose
 * profile up: `docker compose --profile legacy up -d --wait legacy-db`,
 * stopped again after (`docker compose --profile legacy stop legacy-db`).
 */
class RentalCatalogueImportCommand extends Command
{
    protected $signature = 'rental:catalogue:import
        {--verify : Run rental:catalogue:verify immediately after importing}';

    protected $description = 'Import rental categories, products, translations and tariffs from the legacy prokat database';

    public function __construct(
        private readonly CatalogueImporter $importer,
        private readonly CatalogueReconciler $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing rental catalogue from legacy-db (prokat)...');

        $summary = $this->importer->import();

        $this->components->info('Categories: '.$summary->categoriesImported
            .' (ru translations: '.$summary->categoryTranslationsRu
            .', uk translations: '.$summary->categoryTranslationsUk.')');
        $this->components->info('Products: '.$summary->productsImported
            .' (ru translations: '.$summary->productTranslationsRu
            .', uk translations: '.$summary->productTranslationsUk.')');
        $this->components->info('Tariffs: '.$summary->tariffsImported.', tiers: '.$summary->tariffTiersImported);

        if ($summary->productsSkipped !== []) {
            $this->components->warn('Skipped '.count($summary->productsSkipped).' legacy product(s):');
            foreach ($summary->productsSkipped as $legacyId => $reason) {
                $this->line("  legacy_id={$legacyId}: {$reason}");
            }
        }

        if ($summary->summaryTooLong !== []) {
            $this->components->warn('summary too long for varchar(255), stored as null for: '.implode(', ', $summary->summaryTooLong));
        }

        if (! $this->option('verify')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info('Running rental:catalogue:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }
}
