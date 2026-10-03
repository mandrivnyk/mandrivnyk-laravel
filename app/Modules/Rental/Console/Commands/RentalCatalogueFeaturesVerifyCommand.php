<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\FeatureReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-89-features-etl.md, "Готово, коли". Standalone, independent of
 * `rental:catalogue:features:import`. Requires the `legacy` compose profile up.
 */
class RentalCatalogueFeaturesVerifyCommand extends Command
{
    protected $signature = 'rental:catalogue:features:verify';

    protected $description = 'Reconcile the imported characteristics against the legacy prokat database';

    public function __construct(private readonly FeatureReconciler $reconciler)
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
