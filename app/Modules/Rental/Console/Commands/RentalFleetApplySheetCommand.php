<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Fleet\Sheet\FleetSheetApplier;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * docs/tasks/P-123-fleet-from-sheet-apply.md. Dry run unless `--apply` is given: the dry run
 * is a separate code path that only reads. Money fields do not exist in this import.
 */
class RentalFleetApplySheetCommand extends Command
{
    protected $signature = 'rental:fleet:apply-sheet
        {file? : Owner-confirmed proposal TSV (default docs/migration/fleet-from-sheet.tsv)}
        {--location= : Code of the location every created unit starts in (required with --apply)}
        {--assign= : TSV of "model<TAB>product_id" for rows the guess left open}
        {--apply : Write; without it nothing is written}';

    protected $description = 'Create fleet units and short names from the owner-confirmed sheet proposal (dry run by default)';

    public function handle(FleetSheetApplier $applier): int
    {
        $apply = (bool) $this->option('apply');
        try {
            $rows = $applier->readProposal((string) ($this->argument('file') ?: base_path('docs/migration/fleet-from-sheet.tsv')));
            $assign = $this->option('assign') ? $applier->readAssignments((string) $this->option('assign')) : [];
            $location = null;
            if ($this->option('location') !== null || $apply) {
                $location = Location::query()->where('code', (string) $this->option('location'))->where('is_active', true)->first();
                if (! $location) {
                    throw new RuntimeException('--location must name an active location code'.($apply ? ' (required with --apply).' : '.'));
                }
            }
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $plan = $applier->plan($rows, $assign);
        $s = $plan['summary'];

        $this->line($apply ? 'APPLY' : 'DRY RUN (nothing is written)');
        $counts = [];
        foreach ($plan['rows'] as $p) {
            $counts[$p['confidence']] = ($counts[$p['confidence']] ?? 0) + 1;
            if ($p['units'] !== null && $p['units'] > 0) {
                $this->line(sprintf('%-14s %-18s units=%-3d product=%s  %s', $p['confidence'], $p['model'], $p['units'],
                    $p['product_id'] ?? '-', $p['skip'] ?? ($p['create'] > 0 ? "create {$p['create']}" : ''))
                    .($p['product_id'] === null && $p['candidate_ids'] !== [] ? '  candidates (to assign by hand): '.implode(',', array_slice($p['candidate_ids'], 0, 5)) : ''));
            }
        }
        $this->line('Match confidence over all rows: '.json_encode($counts));
        $this->line(sprintf('Rows: %d (quantity known %d: positive %d, zero %d; quantity empty, sheet cannot count %d)',
            $s['rows'], $s['rows'] - $s['quantity_empty'], $s['rows_with_units'], $s['quantity_zero'], $s['quantity_empty']));
        $this->line(sprintf('Rows with a positive quantity: confident/assigned %d, left unassigned %d', $s['confident'], $s['unassigned']));
        $this->line(sprintf('Units to create: %d on %d models (tracking to enable: %d); rows skipped: %d; rows not matched to a product: %d',
            $s['units_to_create'], $s['rows_creating'], $s['tracking_to_enable'], $s['rows_skipped'], $s['unmatched_rows']));
        $this->line(sprintf('Short names to set: %d; entered-by-hand names kept, sheet overwrite skipped: %d', $s['names_to_set'], $s['name_overwrites_skipped']));
        foreach ($plan['rows'] as $p) {
            if ($p['skip'] !== null && $p['product_id'] !== null) {
                $this->line("SKIPPED ROW: {$p['model']}: {$p['skip']}");
            }
            if ($p['name'] === 'kept') {
                $this->line("NAME KEPT (not overwritten): {$p['model']}");
            }
        }

        if (! $apply) {
            return self::SUCCESS;
        }

        $done = $applier->apply($plan, $location->id);
        foreach ($done['skipped'] as $m) {
            $this->line("SKIPPED ROW: {$m}");
        }
        $this->line(sprintf('Created %d units; short names set %d; tracking enabled on %d models', $done['created'], $done['names_set'], $done['tracking_enabled']));

        return $this->verify($plan, $done) ? self::SUCCESS : self::FAILURE;
    }

    /** Reconciliation: expected (TSV side) against what the database holds (application side). */
    private function verify(array $plan, array $done): bool
    {
        $ok = true;
        $expected = 0;
        $found = 0;
        $badNo = 0;
        $badTrack = 0;
        foreach ($plan['rows'] as $p) {
            if ($p['create'] === 0 || $p['product_id'] === null) {
                continue;
            }
            $product = \App\Modules\Rental\Models\CatalogueProduct::query()->find($p['product_id']);
            $units = FleetUnit::query()->where('catalogue_product_id', $p['product_id']);
            $count = (clone $units)->count();
            if ($count === 0) {
                continue; // skipped at write time, already reported
            }
            $expected += $p['create'];
            $found += $count;
            $base = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $product->short_name));
            // Binary comparison: the legacy and app collations ignore diacritics.
            $binary = (clone $units)->whereRaw('inventory_no LIKE BINARY ?', [$base.' №%'])->count();
            $badNo += $count - $binary;
            $badTrack += $product->tracks_units ? 0 : 1;
        }
        $this->line("RECONCILE units: sheet side {$expected}, database side {$found}".($expected === $found ? ' OK' : ' MISMATCH'));
        $this->line("RECONCILE inventory numbers not matching `<short name> №N` byte for byte (LIKE BINARY): {$badNo}".($badNo === 0 ? ' OK' : ' MISMATCH'));
        $this->line("RECONCILE tracked models with units but tracking off: {$badTrack}".($badTrack === 0 ? ' OK' : ' MISMATCH'));
        $this->line('RECONCILE money fields: none in this import');
        $ok = $expected === $found && $badNo === 0 && $badTrack === 0;

        return $ok;
    }
}
