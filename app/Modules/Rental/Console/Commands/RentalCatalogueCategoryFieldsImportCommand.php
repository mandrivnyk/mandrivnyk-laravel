<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\CategoryFieldsImporter;
use App\Modules\Rental\Etl\CategoryFieldsReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-90-category-fields.md. Requires the `legacy` compose profile
 * up, and `rental:catalogue:import` and `rental:catalogue:features:import`
 * to have run (categories and characteristics are found by `legacy_id`).
 * Writes only the P-90 columns of `catalogue_categories`, `seo_keywords` of
 * `catalogue_category_translations` and `catalogue_category_filter`. Run on
 * dev only by the person applying the report; elsewhere with an explicit
 * `DB_DATABASE`.
 */
class RentalCatalogueCategoryFieldsImportCommand extends Command
{
    protected $signature = 'rental:catalogue:category-fields:import
        {--verify : Run rental:catalogue:category-fields:verify immediately after importing}';

    protected $description = 'Import category keywords, listing switches, homepage flag and ordered filters from the legacy prokat database';

    public function __construct(
        private readonly CategoryFieldsImporter $importer,
        private readonly CategoryFieldsReconciler $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing category fields from legacy-db (prokat)...');

        $s = $this->importer->import();

        $this->components->info("Categories updated: {$s->categoriesUpdated} (with subcategory products: {$s->includesSubcategoryProducts}, on homepage: {$s->showOnHomepage})");
        $this->components->info("Keywords: ru {$s->keywordsRu}, uk {$s->keywordsUk}");
        $this->components->info("Filters: {$s->categoriesWithFilters} categories, {$s->filterLinks} links (pruned: {$s->filterLinksPruned})");

        if ($s->skippedNoCategory !== []) {
            $this->components->warn('Skipped, category not imported (legacy ids): '.implode(', ', $s->skippedNoCategory));
        }
        if ($s->skippedNoTranslation !== []) {
            $this->components->warn('Keywords with no translation row to hold them: '.implode(', ', $s->skippedNoTranslation));
        }
        if ($s->unresolvedFilterTokens !== []) {
            $this->components->warn('Filter items with no characteristic (category:item): '.implode(', ', $s->unresolvedFilterTokens));
        }

        if (! $this->option('verify')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info('Running rental:catalogue:category-fields:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }
}
