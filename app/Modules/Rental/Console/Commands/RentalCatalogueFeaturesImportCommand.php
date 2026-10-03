<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\FeatureImporter;
use App\Modules\Rental\Etl\FeatureReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-89-features-etl.md. Requires the `legacy` compose profile up:
 * `docker compose --profile legacy up -d --wait legacy-db`. Requires
 * `rental:catalogue:import` and `rental:catalogue:variants:import` to have
 * run (values attach to products and variants by `legacy_id`).
 *
 * Writes `catalogue_products.catalogue_product_type_id` and nothing else on
 * products. Run on dev only by the person applying the report; elsewhere with
 * an explicit `DB_DATABASE`.
 */
class RentalCatalogueFeaturesImportCommand extends Command
{
    protected $signature = 'rental:catalogue:features:import
        {--verify : Run rental:catalogue:features:verify immediately after importing}';

    protected $description = 'Import product types, characteristics, their values and Ukrainian names from the legacy prokat database';

    public function __construct(
        private readonly FeatureImporter $importer,
        private readonly FeatureReconciler $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing product types and characteristics from legacy-db (prokat)...');

        $s = $this->importer->import();

        $this->components->info("Types: {$s->types} (ru names: {$s->typeTranslationsRu}); products given a type: {$s->productsTyped}");
        $this->components->info("Attributes: {$s->attributes} (ru: {$s->attributeTranslationsRu}, uk: {$s->attributeTranslationsUk}); 2d/3d containers: {$s->containers}, components with a container: {$s->components}");
        $this->components->info("Type -> attribute links: {$s->typeAttributeLinks} (of them on containers: {$s->typeAttributeLinksOnContainers})");
        $this->components->info("Value options: {$s->options} (boolean: {$s->booleanOptions}; translations ru: {$s->optionTranslationsRu}, uk: {$s->optionTranslationsUk})");
        $this->components->info("Values: {$s->values} (on variants: {$s->valuesOnVariants}; pruned as gone from legacy: {$s->valuesPruned})");

        if (! $this->option('verify')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info('Running rental:catalogue:features:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }
}
