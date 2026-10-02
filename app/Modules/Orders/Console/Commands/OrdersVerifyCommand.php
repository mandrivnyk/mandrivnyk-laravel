<?php

namespace App\Modules\Orders\Console\Commands;

use App\Modules\Orders\Etl\OrderReconciler;
use Illuminate\Console\Command;

/** P-59, "Звірка". Standalone; requires the `legacy` compose profile up. Counts, sums and legacy ids only. */
class OrdersVerifyCommand extends Command
{
    protected $signature = 'orders:verify';

    protected $description = 'Reconcile imported orders against the legacy prokat database';

    public function __construct(private readonly OrderReconciler $reconciler)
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
