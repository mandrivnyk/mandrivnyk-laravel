<?php

namespace App\Modules\Customers\Console\Commands;

use App\Modules\Customers\Etl\ClientImporter;
use App\Modules\Customers\Etl\ClientReconciler;
use Illuminate\Console\Command;

/**
 * P-55, docs/tasks/P-55-clients-etl.md. Requires the `legacy` compose profile
 * up (both databases, `prokat` and `mandrivnyk`); stop it after unless
 * another session may be using it. Prints counts only — never a name, a
 * phone or an address.
 */
class ClientsImportCommand extends Command
{
    protected $signature = 'customers:clients:import
        {--verify : Run customers:clients:verify immediately after importing}';

    protected $description = 'Import clients (contacts with at least one order) from the legacy prokat and store databases, merging across sites by phone';

    public function __construct(private readonly ClientImporter $importer, private readonly ClientReconciler $reconciler)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing clients from legacy-db (prokat + mandrivnyk)...');

        $summary = $this->importer->import();
        $plan = $summary->plan;

        $this->components->info(sprintf('Selected contacts with an order: prokat %d, shop %d', $plan->selected['prokat'], $plan->selected['shop']));
        $this->components->info(sprintf('Merged across sites: %d (ambiguous phone keys left unmerged: %d)', $plan->merged, $plan->ambiguousKeys));
        $this->components->info(sprintf('Pairs with a field conflict (prokat wins): %d', $plan->divergentPairs));
        foreach ($plan->divergentByField as $field => $n) {
            $this->line("  {$field}: {$n}");
        }
        $this->components->info(sprintf('Pairs where prokat was blank and the store filled a field: %d', $plan->gapFilledPairs));
        $this->components->info(sprintf(
            'Clients: created %d, updated %d, unchanged %d; links created %d, repointed %d; orphans removed %d; stale links %d',
            $summary->created, $summary->updated, $summary->unchanged,
            $summary->linksCreated, $summary->linksRepointed, $summary->orphansRemoved, $summary->staleLinks,
        ));
        $this->components->info(sprintf(
            'Phone without nine digits (no phone_key): prokat %d, shop %d; no phone at all: prokat %d, shop %d',
            $plan->shortPhone['prokat'], $plan->shortPhone['shop'], $plan->noPhone['prokat'], $plan->noPhone['shop'],
        ));

        if (! $this->option('verify')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info('Running customers:clients:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }
}
