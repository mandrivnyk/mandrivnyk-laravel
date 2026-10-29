<?php

namespace App\Modules\Content\Console\Commands;

use App\Modules\Content\Etl\PageImporter;
use App\Modules\Content\Etl\PageReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-308-the-static-pages-have-no-table.md. Requires the `legacy` compose profile up.
 * Writes only `static_pages` and `static_page_translations`.
 */
class ContentPagesImportCommand extends Command
{
    protected $signature = 'content:pages:import
        {--verify : Run content:pages:verify immediately after importing}';

    protected $description = 'Import the static pages (shop_page) from the legacy prokat database';

    public function __construct(
        private readonly PageImporter $importer,
        private readonly PageReconciler $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing static pages from legacy-db (prokat)...');

        $s = $this->importer->import();

        $this->components->info("Pages: {$s->pages} (created {$s->pagesCreated}, updated {$s->pagesUpdated}, unchanged {$s->pagesUnchanged}); with both languages: {$s->paired}, with one: {$s->single}");
        $this->components->info("Translations: {$s->translations} (created {$s->translationsCreated}, updated {$s->translationsUpdated}, unchanged {$s->translationsUnchanged}); pruned as gone from legacy: {$s->pruned}");

        $this->components->info("Ours, edited in the admin and left untouched (P-550): {$s->ours} pages".($s->oursGone > 0 ? "; {$s->oursGone} of them are no longer in the legacy and were kept, not pruned" : ''));
        $this->components->info('Skipped by name (not static pages): '.($s->skipped === [] ? '-' : count($s->skipped).' rows, legacy id '.implode(', ', $s->skipped)));

        if (! $this->option('verify')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info('Running content:pages:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }
}
