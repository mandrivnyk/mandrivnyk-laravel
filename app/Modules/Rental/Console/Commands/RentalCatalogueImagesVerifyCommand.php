<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\ImageReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/E-07-product-images-etl.md, "Готово, коли". Standalone,
 * independent of `rental:catalogue:images:import`. Requires the `legacy`
 * compose profile up (see that command's docblock).
 */
class RentalCatalogueImagesVerifyCommand extends Command
{
    protected $signature = 'rental:catalogue:images:verify';

    protected $description = 'Reconcile the imported product images against the legacy prokat database and wa-data/protected';

    public function __construct(private readonly ImageReconciler $reconciler)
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
