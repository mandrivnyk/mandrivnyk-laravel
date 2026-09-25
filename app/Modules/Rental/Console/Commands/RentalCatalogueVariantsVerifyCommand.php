<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\VariantReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/E-06-product-variants-etl.md, "Готово, коли". Standalone,
 * independent of `rental:catalogue:variants:import`. Requires the `legacy`
 * compose profile up (see that command's docblock).
 */
class RentalCatalogueVariantsVerifyCommand extends Command
{
    protected $signature = 'rental:catalogue:variants:verify';

    protected $description = 'Reconcile the imported product variants against the legacy prokat database';

    public function __construct(private readonly VariantReconciler $reconciler)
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
