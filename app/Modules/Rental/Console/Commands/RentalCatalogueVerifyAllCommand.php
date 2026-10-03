<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Etl\CategoryFieldsReconciler;
use App\Modules\Rental\Etl\CategoryImageReconciler;
use App\Modules\Rental\Etl\FeatureReconciler;
use App\Modules\Rental\Etl\ImageReconciler;
use App\Modules\Rental\Etl\ReconciliationReport;
use App\Modules\Rental\Etl\TagReconciler;
use App\Modules\Rental\Etl\VariantReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-30-verify-all.md. Runs every `rental:catalogue:*:verify`
 * reconciliation in one command instead of three separate ones a person has
 * to remember on their own. `docs/tasks/P-29-variant-stock-reconciliation.md`
 * found `rental:catalogue:variants:verify` red for an unknown stretch of
 * time — the importer it checked had been fixed, but nobody ran the
 * reconciliation on its own to notice. The three commands this wraps stay;
 * this one exists so "did the whole catalogue reconcile" is a single
 * command someone can actually remember to run, not three.
 *
 * Every reconciliation runs regardless of whether an earlier one failed —
 * CLAUDE.md: "Задача не виконана без звірки, яка збіглася." A run that
 * stopped at the first mismatch would hide the other two, which is exactly
 * the kind of partial check P-30 exists to rule out. `runStep()` below
 * always returns rather than throwing, and the calls in `handle()`
 * are plain array entries, not a short-circuiting chain — nothing here can
 * skip a later reconciliation because an earlier one failed.
 */
class RentalCatalogueVerifyAllCommand extends Command
{
    protected $signature = 'rental:catalogue:verify-all';

    protected $description = 'Run every rental catalogue reconciliation (catalogue, variants, images, category images, category fields, characteristics, tags) and report which ones matched';

    public function __construct(
        private readonly CatalogueReconciler $catalogue,
        private readonly VariantReconciler $variants,
        private readonly ImageReconciler $images,
        private readonly CategoryImageReconciler $categoryImages,
        private readonly CategoryFieldsReconciler $categoryFields,
        private readonly FeatureReconciler $features,
        private readonly TagReconciler $tags,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $results = [
            'rental:catalogue:verify' => $this->runStep('rental:catalogue:verify', fn () => $this->catalogue->run()),
            'rental:catalogue:variants:verify' => $this->runStep('rental:catalogue:variants:verify', fn () => $this->variants->run()),
            'rental:catalogue:images:verify' => $this->runStep('rental:catalogue:images:verify', fn () => $this->images->run()),
            // P-51: category pictures are part of "did the whole catalogue reconcile".
            'rental:catalogue:category-images:verify' => $this->runStep('rental:catalogue:category-images:verify', fn () => $this->categoryImages->run()),
            // P-90: category fields (keywords, switches, ordered filters).
            'rental:catalogue:category-fields:verify' => $this->runStep('rental:catalogue:category-fields:verify', fn () => $this->categoryFields->run()),
            // P-89: characteristics are part of the catalogue too; a forgotten
            // separate check is how P-29 went red unseen.
            'rental:catalogue:features:verify' => $this->runStep('rental:catalogue:features:verify', fn () => $this->features->run()),
            // P-92: tags and the keyword guard.
            'rental:catalogue:tags:verify' => $this->runStep('rental:catalogue:tags:verify', fn () => $this->tags->run()),
        ];

        $this->components->info('== Підсумок ==');

        $failed = [];
        foreach ($results as $label => $ok) {
            $this->line(sprintf('[%s] %s', $ok ? 'OK' : 'MISMATCH', $label));
            if (! $ok) {
                $failed[] = $label;
            }
        }

        if ($failed === []) {
            $this->components->info('Усі звірки зійшлися.');

            return self::SUCCESS;
        }

        $this->components->error('Не зійшлися: '.implode(', ', $failed));

        return self::FAILURE;
    }

    /**
     * Runs one reconciliation, prints its lines exactly as its own
     * standalone command would, and returns whether it matched — never
     * throws or exits, so `handle()`'s three calls above always all run.
     *
     * @param  callable(): ReconciliationReport  $run
     */
    private function runStep(string $label, callable $run): bool
    {
        $this->components->info("== {$label} ==");

        $report = $run();

        foreach ($report->lines as $line) {
            $this->line($line);
        }

        if ($report->ok) {
            $this->components->info("{$label}: OK.");
        } else {
            $this->components->error("{$label}: mismatches found — see MISMATCH lines above.");
        }

        return $report->ok;
    }
}
