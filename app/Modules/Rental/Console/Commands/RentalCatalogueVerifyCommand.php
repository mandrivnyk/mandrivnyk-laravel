<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\CatalogueReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/E-01-rental-catalogue-etl.md, "Звірка — обовʼязкова частина
 * задачі". Standalone, independent of `rental:catalogue:import` — safe to
 * run on its own against whatever is currently in the app database.
 * Requires the `legacy` compose profile up (see that command's docblock).
 */
class RentalCatalogueVerifyCommand extends Command
{
    protected $signature = 'rental:catalogue:verify';

    protected $description = 'Reconcile the imported rental catalogue against the legacy prokat database';

    public function __construct(private readonly CatalogueReconciler $reconciler)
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
