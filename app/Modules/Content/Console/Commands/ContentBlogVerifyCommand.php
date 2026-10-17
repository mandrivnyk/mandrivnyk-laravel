<?php

namespace App\Modules\Content\Console\Commands;

use App\Modules\Content\Etl\BlogReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-313-the-blog-data.md. Standalone; requires the `legacy` profile up.
 */
class ContentBlogVerifyCommand extends Command
{
    protected $signature = 'content:blog:verify';

    protected $description = 'Reconcile the imported blogs against the legacy prokat database';

    public function __construct(private readonly BlogReconciler $reconciler)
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
