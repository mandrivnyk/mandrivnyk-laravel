<?php

namespace App\Modules\Customers\Console\Commands;

use App\Modules\Customers\Etl\ClientReconciler;
use Illuminate\Console\Command;

/** P-55, "Звірка". Standalone; requires the `legacy` compose profile up. Counts and legacy ids only. */
class ClientsVerifyCommand extends Command
{
    protected $signature = 'customers:clients:verify';

    protected $description = 'Reconcile imported clients against the legacy prokat and store databases';

    public function __construct(private readonly ClientReconciler $reconciler)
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
