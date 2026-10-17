<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\CollectionImporter;
use App\Modules\Rental\Etl\CollectionReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-309-collections-and-related-products.md. Requires the `legacy` compose profile up.
 * Writes only the four `catalogue_collection*` / `catalogue_product_relations` tables.
 */
class RentalCatalogueCollectionsImportCommand extends Command
{
    protected $signature = 'rental:catalogue:collections:import
        {--verify : Run rental:catalogue:collections:verify immediately after importing}';

    protected $description = 'Import collections (shop_set) and related products (shop_product_related) from the legacy prokat database';

    public function __construct(
        private readonly CollectionImporter $importer,
        private readonly CollectionReconciler $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing collections and product relations from legacy-db (prokat)...');

        $s = $this->importer->import();

        $this->components->info("Collections: {$s->collections} (created {$s->collectionsCreated}, updated {$s->collectionsUpdated}, unchanged {$s->collectionsUnchanged}); ru names: {$s->translations}");
        $this->components->info("Entries: {$s->entries} (created {$s->entriesCreated}, updated {$s->entriesUpdated}, unchanged {$s->entriesUnchanged}); not imported, empty set_id: {$s->noSet}");
        $this->components->info("Relations: {$s->relations} (created {$s->relationsCreated}, updated {$s->relationsUpdated}, unchanged {$s->relationsUnchanged}); pruned as gone from legacy: {$s->pruned}");
        foreach ($s->entriesSkipped as $k) {
            $this->components->warn("Entry skipped, product not in our catalogue: {$k}");
        }
        foreach ($s->relationsSkipped as $k) {
            $this->components->warn("Relation skipped: {$k}");
        }

        if (! $this->option('verify')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }
}
