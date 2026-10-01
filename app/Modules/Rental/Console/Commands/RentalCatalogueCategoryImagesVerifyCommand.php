<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\CategoryImageReconciler;
use Illuminate\Console\Command;

/**
 * P-51. Standalone reconciliation of the imported category pictures; needs the
 * `legacy` compose profile up.
 */
class RentalCatalogueCategoryImagesVerifyCommand extends Command
{
    protected $signature = 'rental:catalogue:category-images:verify';

    protected $description = 'Reconcile the imported category pictures against the legacy prokat database and wa-data';

    public function __construct(private readonly CategoryImageReconciler $reconciler)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $report = $this->reconciler->run();

        foreach ($report->lines as $line) {
            $this->line($line);
        }

        if ($report->ok) {
            $this->components->info('Reconciliation OK.');

            return self::SUCCESS;
        }

        $this->components->error('Reconciliation found mismatches — see MISMATCH lines above.');

        return self::FAILURE;
    }
}
