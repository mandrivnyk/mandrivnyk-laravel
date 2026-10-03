<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\TagImporter;
use App\Modules\Rental\Etl\TagReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-92-product-tags-keywords.md. Requires the `legacy` compose
 * profile up and `rental:catalogue:import` to have run (links attach to
 * products by `legacy_id`). Writes only `catalogue_tags`,
 * `catalogue_tag_translations` and `catalogue_product_tag`. Run on dev only by
 * the person applying the report; elsewhere with an explicit `DB_DATABASE`.
 */
class RentalCatalogueTagsImportCommand extends Command
{
    protected $signature = 'rental:catalogue:tags:import
        {--verify : Run rental:catalogue:tags:verify immediately after importing}';

    protected $description = 'Import product tags and their Ukrainian names from the legacy prokat database';

    public function __construct(
        private readonly TagImporter $importer,
        private readonly TagReconciler $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing product tags from legacy-db (prokat)...');

        $s = $this->importer->import();

        $this->components->info("Tags: {$s->tags} (names ru: {$s->translationsRu}, uk: {$s->translationsUk}); pruned as gone from legacy: {$s->tagsPruned}");
        $this->components->info("Product links: {$s->productLinks} (skipped, product not imported: {$s->linksSkippedNoProduct}; pruned: {$s->linksPruned})");

        if (! $this->option('verify')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info('Running rental:catalogue:tags:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }
}
