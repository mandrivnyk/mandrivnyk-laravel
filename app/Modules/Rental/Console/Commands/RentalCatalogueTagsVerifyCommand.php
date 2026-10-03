<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\TagReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-92-product-tags-keywords.md, "Готово, коли". Standalone, independent of
 * `rental:catalogue:tags:import`. Requires the `legacy` compose profile up.
 */
class RentalCatalogueTagsVerifyCommand extends Command
{
    protected $signature = 'rental:catalogue:tags:verify';

    protected $description = 'Reconcile the imported tags against the legacy prokat database';

    public function __construct(private readonly TagReconciler $reconciler)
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
