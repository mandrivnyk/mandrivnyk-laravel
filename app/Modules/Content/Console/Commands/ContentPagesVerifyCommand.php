<?php

namespace App\Modules\Content\Console\Commands;

use App\Modules\Content\Etl\PageReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-308-the-static-pages-have-no-table.md. Standalone; requires the `legacy` profile up.
 */
class ContentPagesVerifyCommand extends Command
{
    protected $signature = 'content:pages:verify';

    protected $description = 'Reconcile the imported static pages against the legacy prokat database';

    public function __construct(private readonly PageReconciler $reconciler)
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
