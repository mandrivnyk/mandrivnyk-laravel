<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\CategoryFieldsReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-90-category-fields.md, "Готово, коли". Standalone, independent
 * of `rental:catalogue:category-fields:import`. Requires the `legacy` profile up.
 */
class RentalCatalogueCategoryFieldsVerifyCommand extends Command
{
    protected $signature = 'rental:catalogue:category-fields:verify';

    protected $description = 'Reconcile the imported category fields against the legacy prokat database';

    public function __construct(private readonly CategoryFieldsReconciler $reconciler)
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
