<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Fleet\Sheet\FleetModelMap;
use App\Modules\Rental\Fleet\Sheet\SheetBookingStripsReader;
use App\Modules\Rental\Fleet\Sheet\SheetStripsReconciler;
use App\Modules\Rental\ShopTime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * docs/tasks/P-144-sheet-future-bookings-read.md. Reads the DAY cells of the owner's xlsx, lists
 * the strips (a unit held from its first legend code to the closing one), sets them against
 * `rental_bookings` and names everything it could not read by coordinate.
 *
 * Writes two TSV files and nothing else: the database is only SELECTed. No cell value reaches
 * the output; see {@see SheetBookingStripsReader}.
 */
class RentalFleetReadSheetBookingsCommand extends Command
{
    protected $signature = 'rental:fleet:read-sheet-bookings {file : Path to the owner\'s xlsx}
        {--output= : strips TSV (default storage/app/private/sheet-bookings.tsv); the unread list goes next to it as *-unread.tsv}
        {--map= : model map (default config fleet.model_map, docs/migration/fleet-model-map.tsv)}
        {--colour-strips : a coloured day cell no code explains is a strip of unknown kind (empty codes), not an unread cell (P-164). Use it for the 2026 file only: it would add 1766 strips of unknown kind to the 2023-25 file, whose 785 strips are a finished record nothing reads. A one-day fill across (at least 10 and 80% of) the units of a block is the manager mark of the day the Kyiv point closed, not occupancy, and is dropped and named}
        {--today= : Y-m-d, the day that splits past from future (default: today)}';

    protected $description = 'Read the day cells of the rental spreadsheet into a list of strips and compare it with rental_bookings; writes nothing to the database';

    public function handle(SheetBookingStripsReader $reader, FleetModelMap $maps, SheetStripsReconciler $reconciler): int
    {
        $today = (string) ($this->option('today') ?: ShopTime::dateString());
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) {
            $this->components->error('--today must be Y-m-d.');

            return self::FAILURE;
        }

        try {
            $result = $reader->withColourStrips((bool) $this->option('colour-strips'))->read((string) $this->argument('file'));
            $mapPath = (string) ($this->option('map') ?: config('fleet.model_map'));
            $decisions = $maps->decisions($maps->read($mapPath));
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $bookings = [];
        foreach (DB::table('rental_bookings')->select('id as booking_id', 'catalogue_product_id as product_id', 'date_from as d_from', 'date_to as d_to')->get() as $r) {
            $bookings[] = ['id' => (int) $r->booking_id, 'product' => (int) $r->product_id, 'from' => substr((string) $r->d_from, 0, 10), 'to' => substr((string) $r->d_to, 0, 10)];
        }
        $rec = $reconciler->reconcile($result->strips, $result->blocks, $decisions, $bookings, $today);

        $output = (string) ($this->option('output') ?: storage_path('app/private/sheet-bookings.tsv'));
        $unreadPath = (preg_replace('/\.tsv$/', '', $output) ?? $output).'-unread.tsv';
        if (@file_put_contents($output, $result->stripsTsv($rec['verdicts'])) === false || @file_put_contents($unreadPath, $result->unreadTsv()) === false) {
            $this->components->error("Cannot write {$output} / {$unreadPath}");

            return self::FAILURE;
        }
        $this->line("Wrote {$output}");
        $this->line("Wrote {$unreadPath}");

        $this->summary($result, $rec, $today, count($bookings));

        return self::SUCCESS;
    }

    /** @param array<string,mixed> $rec */
    private function summary($result, array $rec, string $today, int $bookingCount): void
    {
        $read = array_filter($result->blocks, fn ($b) => $b['read']);
        $this->line(sprintf('BLOCKS: %d read, %d not read', count($read), count($result->blocks) - count($read)));
        $perSheet = [];
        foreach ($result->strips as $i => $s) {
            $perSheet[$s['sheet']][] = $i;
        }
        ksort($perSheet, SORT_STRING);
        foreach ($perSheet as $sheet => $idx) {
            $this->line(sprintf('%s: %d strips', $sheet, count($idx)));
        }
        $total = count($result->strips);
        $closed = count(array_filter($result->strips, fn ($s) => $s['closed']));
        $this->line(sprintf('STRIPS: %d (closed by С: %d, not closed: %d)', $total, $closed, $total - $closed));

        $codes = [];
        foreach ($result->strips as $s) {
            $first = $s['codes'] === '' ? 'unknown (colour only)' : explode('>', $s['codes'])[0];
            $codes[$first] = ($codes[$first] ?? 0) + 1;
        }
        ksort($codes, SORT_STRING);
        foreach ($codes as $c => $n) {
            $this->line("STRIPS OPENED BY {$c}: {$n}");
        }

        $this->line(sprintf('STRIPS vs DATABASE (%d bookings): match %d, sheet-only %d, unmapped model %d',
            $bookingCount, $rec['strips']['match'], $rec['strips']['sheet-only'], $rec['strips']['unmapped']));
        $this->line(sprintf('BOOKINGS vs SHEET: matched %d, db-only %d, outside sheet window %d, product not on sheet %d',
            $rec['bookings']['matched'], $rec['bookings']['db-only'], $rec['bookings']['outside-sheet-window'], $rec['bookings']['product-not-on-sheet']));
        $this->line(sprintf('BOOKINGS ENDING %s OR LATER: matched %d, db-only %d, outside sheet window %d, product not on sheet %d',
            $today, $rec['futureBookings']['matched'], $rec['futureBookings']['db-only'], $rec['futureBookings']['outside-sheet-window'], $rec['futureBookings']['product-not-on-sheet']));

        $after = array_filter($result->strips, fn ($s) => $s['from'] > $today);
        $spans = array_filter($result->strips, fn ($s) => $s['from'] <= $today && $s['to'] >= $today);
        $this->line(sprintf('STRIPS AFTER %s: %d start later, %d span the day (to >= day); %d of the latter not closed', $today, count($after), count($spans),
            count(array_filter($spans, fn ($s) => ! $s['closed']))));
        $latest = $result->strips === [] ? '-' : max(array_column($result->strips, 'to'));
        $this->line(sprintf('LATEST STRIP DATE: %s; STRIPS CROSSING %s: %d (of them with unknown kind: %d)', $latest, $today, count($spans),
            count(array_filter($spans, fn ($s) => $s['codes'] === ''))));
        $this->markerWarnings($result);
        $months = [];
        foreach (array_merge($after, $spans) as $s) {
            $months[substr($s['from'], 0, 7)] = ($months[substr($s['from'], 0, 7)] ?? 0) + 1;
        }
        ksort($months);
        foreach ($months as $m => $n) {
            $this->line("  FUTURE STRIPS STARTING {$m}: {$n}");
        }

        $reasons = [];
        foreach ($result->unread as $u) {
            $reasons[$u['reason']]['runs'] = ($reasons[$u['reason']]['runs'] ?? 0) + 1;
            $reasons[$u['reason']]['cells'] = ($reasons[$u['reason']]['cells'] ?? 0) + $u['cells'];
        }
        ksort($reasons, SORT_STRING);
        foreach ($reasons as $r => $n) {
            $this->line(sprintf('UNREAD %s: %d cells in %d runs (coordinates in the unread file)', $r, $n['cells'], $n['runs']));
        }
        foreach ($result->skippedSheets as $name) {
            $this->line("NOT A CALENDAR (skipped): {$name}");
        }
        foreach ($result->blocks as $b) {
            if (! $b['read']) {
                $this->line("BLOCK NOT READ: {$b['sheet']} / {$b['block']}");
            }
        }
    }

    /**
     * A colour with no code that fills (nearly) every unit column of a block on the same days is more
     * likely a row marker than occupancy. Nothing is dropped; the doubt is named, for the owner to settle.
     */
    private function markerWarnings($result): void
    {
        $units = [];
        foreach ($result->blocks as $b) {
            $units[$b['sheet']."\t".$b['block']] = $b['units'];
        }
        $groups = [];
        foreach ($result->strips as $s) {
            if ($s['codes'] === '' && isset($s['colour'])) {
                $groups[$s['sheet']."\t".$s['block']."\t".$s['from']."\t".$s['to']."\t".$s['colour']][] = 1;
            }
        }
        ksort($groups, SORT_STRING);
        foreach ($groups as $key => $list) {
            [$sheet, $block, $from, $to, $colour] = explode("\t", $key);
            $all = $units[$sheet."\t".$block] ?? 0;
            if ($all > 0 && count($list) >= 0.8 * $all) {
                $this->line(sprintf('COLOUR LIKELY A ROW MARKER, NOT OCCUPANCY? %s / %s %s..%s: %d of %d unit columns, one colour (%s)', $sheet, $block, $from, $to, count($list), $all, $colour));
            }
        }
    }
}
