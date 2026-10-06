<?php

namespace App\Modules\Rental\Fleet\Sheet;

/**
 * P-122: what one read of the spreadsheet found. Plain data, no cell contents below the
 * month row — only model names, group names and counts.
 *
 * @phpstan-type Row array{sheet:string,group:string,model:string,units:?int,blocks:int,first:string,last:string}
 */
final class FleetSheetResult
{
    /**
     * @param  list<array{sheet:string,group:string,model:string,units:?int,blocks:int,first:string,last:string}>  $rows  sorted by code points
     * @param  array<string,array{models:int,units:?int,blocksRead:int,blocksUnread:int}>  $sheets  calendar sheets
     * @param  list<string>  $unreadSheets  calendar sheets where no block could be read
     * @param  list<string>  $unreadBlocks  "sheet / row N: reason"
     * @param  list<string>  $droppedMonths  "sheet / block: month name"
     * @param  list<string>  $notCalendar  sheets without a block marker, not read
     * @param  list<string>  $warnings
     * @param  list<string>  $anonymous  numbered columns with no name above them (belong to nobody, in no row)
     * @param  list<string>  $itemSheets  "sheet: reason" for sheets whose header describes single items, not models (P-125); not read, no rows
     */
    public function __construct(
        public readonly array $rows,
        public readonly array $sheets,
        public readonly array $unreadSheets,
        public readonly array $unreadBlocks,
        public readonly array $droppedMonths,
        public readonly array $notCalendar,
        public readonly array $warnings,
        public readonly array $anonymous = [],
        public readonly array $itemSheets = [],
    ) {}

    /** Empty `units` means the sheet cannot count (P-124); 0 means it counted and allotted no places (P-125). Deterministic: LF, trailing newline, byte order (= code point order for UTF-8). */
    public function toTsv(): string
    {
        $out = "sheet\tgroup\tmodel\tunits\tblocks\tfirst_block\tlast_block\n";
        foreach ($this->rows as $r) {
            $out .= implode("\t", [$r['sheet'], $r['group'], $r['model'], $r['units'] ?? '', $r['blocks'], $r['first'], $r['last']])."\n";
        }

        return $out;
    }
}
