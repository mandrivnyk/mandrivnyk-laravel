<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\CategoryImageImporter;
use App\Modules\Rental\Etl\CategoryImageReconciler;
use Illuminate\Console\Command;

/**
 * P-51, docs/tasks/P-51-category-image.md. Its own command, not a part of
 * `rental:catalogue:import` and not of `rental:catalogue:images:import`: the
 * category import is database-only and the product-image one is about
 * `catalogue_images`; this one needs the `wa-data` mount and GD, and writes to
 * a different table. Requires the `legacy` compose profile up and
 * `rental:catalogue:import` to have run (categories are found by `legacy_id`).
 */
class RentalCatalogueCategoryImagesImportCommand extends Command
{
    protected $signature = 'rental:catalogue:category-images:import
        {--verify : Run rental:catalogue:category-images:verify immediately after importing}';

    protected $description = 'Import category pictures from the legacy prokat database and wa-data (originals, else the public copy)';

    public function __construct(
        private readonly CategoryImageImporter $importer,
        private readonly CategoryImageReconciler $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing category pictures from legacy-db (prokat) and wa-data...');

        $summary = $this->importer->import();

        $this->components->info('Pictures: '.$summary->imported.' (originals: '.$summary->fromOriginal.', public copies: '.$summary->fromDerivative.')');
        $this->components->info('Files: '.$summary->filesCopied.' copied, '.$summary->filesAlreadyPresent.' already present');
        $this->components->info('Derivatives generated: '.$summary->derivativesGenerated
            .' ('.$summary->withDerivativesAlreadyPresent.' pictures already had a full set)');

        if ($summary->skippedNoFile !== []) {
            $this->components->warn('Рядки без придатного файла (не перенесені): '.count($summary->skippedNoFile));
            foreach ($summary->skippedNoFile as $legacyId => $reason) {
                $this->line('  '.$legacyId.': '.$reason);
            }
        }
        if ($summary->skippedRemovedLegacyIds !== []) {
            $this->components->info('Свідомо видалені вручну, не повернуті: '.count($summary->skippedRemovedLegacyIds)
                .' (legacy_id: '.implode(', ', $summary->skippedRemovedLegacyIds).')');
        }
        if ($summary->skippedOccupiedLegacyIds !== []) {
            $this->components->warn('У категорії вже є інше (ручне) зображення, рядок не імпортовано, legacy_id: '
                .implode(', ', $summary->skippedOccupiedLegacyIds));
        }
        if ($summary->skippedNoCategory !== []) {
            $this->components->warn('Категорії ще немає в catalogue_categories (запусти rental:catalogue:import), legacy_id рядків: '
                .implode(', ', $summary->skippedNoCategory));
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
