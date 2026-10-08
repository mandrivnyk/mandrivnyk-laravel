<?php

namespace App\Modules\Rental\Fleet\Sheet;

/**
 * P-144: what the day cells of the spreadsheet say, as strips, plus everything that could not be
 * read, named by coordinate. Carries no cell values: there is nothing in it that came from a note.
 */
final class SheetStripsResult
{
    public const STRIP_HEADER = "sheet\tblock\tmodel\tunit\tcolumn\tfrom\tto\tcodes\tclosed\tdb";

    public const UNREAD_HEADER = "sheet\tblock\treason\tcolumn\tday_from\tday_to\tcells\tdetail";

    /**
     * @param  list<array<string,mixed>>  $strips
     * @param  list<array<string,mixed>>  $unread
     * @param  list<array<string,mixed>>  $blocks
     * @param  list<string>  $skippedSheets
     */
    public function __construct(
        public readonly array $strips,
        public readonly array $unread,
        public readonly array $blocks,
        public readonly array $skippedSheets,
    ) {}

    /** @param  list<string>|null  $db  one verdict per strip, in strip order */
    public function stripsTsv(?array $db = null): string
    {
        $out = self::STRIP_HEADER."\n";
        foreach ($this->strips as $i => $s) {
            $out .= implode("\t", [$s['sheet'], $s['block'], $s['model'], $s['unit'], $s['column'], $s['from'], $s['to'], $s['codes'],
                $s['closed'] ? 'yes' : 'no', $db[$i] ?? 'not-compared'])."\n";
        }

        return $out;
    }

    public function unreadTsv(): string
    {
        $out = self::UNREAD_HEADER."\n";
        foreach ($this->unread as $u) {
            $out .= implode("\t", [$u['sheet'], $u['block'], $u['reason'], $u['column'], $u['from'] ?: '', $u['to'] ?: '', $u['cells'], $u['detail']])."\n";
        }

        return $out;
    }
}
