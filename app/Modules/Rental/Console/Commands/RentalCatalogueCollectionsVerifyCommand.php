<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\CollectionReconciler;
use Illuminate\Console\Command;

/** docs/tasks/P-309-collections-and-related-products.md. Standalone; requires the `legacy` profile up. */
class RentalCatalogueCollectionsVerifyCommand extends Command
{
    protected $signature = 'rental:catalogue:collections:verify';

    protected $description = 'Reconcile the imported collections and product relations against the legacy prokat database';

    public function __construct(private readonly CollectionReconciler $reconciler)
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
