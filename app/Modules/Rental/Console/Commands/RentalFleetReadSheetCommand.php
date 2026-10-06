<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Fleet\Sheet\FleetSheetReader;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * docs/tasks/P-122-fleet-from-sheet-read.md. Reads the owner's xlsx (path is an argument,
 * the file stays outside the repository) and writes a TSV proposal. Touches no database.
 */
class RentalFleetReadSheetCommand extends Command
{
    protected $signature = 'rental:fleet:read-sheet {file : Path to the owner\'s xlsx} {--output= : TSV path (default docs/migration/fleet-from-sheet.tsv)}';

    protected $description = 'Read the rental spreadsheet header rows into a fleet proposal (TSV); writes nothing to the database';

    public function handle(FleetSheetReader $reader): int
    {
        try {
            $result = $reader->read((string) $this->argument('file'));
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $output = $this->option('output') ?: base_path('docs/migration/fleet-from-sheet.tsv');
        if (@file_put_contents($output, $result->toTsv()) === false) {
            $this->components->error("Cannot write {$output}");

            return self::FAILURE;
        }

        $this->line("Wrote {$output}");
        foreach ($result->sheets as $name => $s) {
            $this->line(sprintf('%s: %d models, %s, %d blocks read, %d unread', $name, $s['models'],
                $s['units'] === null ? 'units unknown' : $s['units'].' units', $s['blocksRead'], $s['blocksUnread']));
        }
        $known = array_filter(array_column($result->rows, 'units'), fn ($u) => $u !== null);
        $zero = count(array_filter($known, fn ($u) => $u === 0));
        $this->line(sprintf('TOTAL: %d models/rows, %d units (rows with a known quantity: %d, of them zero: %d; quantity empty, sheet cannot count: %d)',
            count($result->rows), array_sum($known), count($known), $zero, count($result->rows) - count($known)));
        foreach ([
            'UNREAD SHEET' => $result->unreadSheets,
            'UNREAD BLOCK' => $result->unreadBlocks,
            'DROPPED MONTH IN MODEL ROW' => $result->droppedMonths,
            'NOT A CALENDAR (skipped)' => $result->notCalendar,
            'SHEET OF ITEM DESCRIPTIONS, NOT MODELS (not read, no rows)' => $result->itemSheets,
            'ANONYMOUS NUMBERED COLUMNS (no name above, given to nobody)' => $result->anonymous,
            'WARNING' => $result->warnings,
        ] as $label => $items) {
            foreach ($items as $item) {
                $this->line("{$label}: {$item}");
            }
        }

        return self::SUCCESS;
    }
}
