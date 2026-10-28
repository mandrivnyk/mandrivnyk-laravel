<?php

namespace App\Modules\Rental\Fleet;

use App\Modules\Rental\Enums\BoardMarkKind;
use App\Modules\Rental\Fleet\Sheet\SheetBookingStripsReader;
use Illuminate\Support\Facades\DB;

/**
 * P-178: the one place the occupancy board's letters and legend words come from. The legend, the
 * cells, the lane and the "how to read" note all ask this, so they cannot disagree; another screen
 * that needs a mark (P-177) asks the same two methods and writes no letter of its own.
 *
 *     app(BoardMarks::class)->mark(BoardMarkKind::Verbal)      // "УБ"
 *     app(BoardMarks::class)->meaning(BoardMarkKind::Verbal)   // "усна бронь"
 *
 * Bound `scoped`: one query per request however many cells draw a mark, dropped when a mark is
 * saved. These are what the board DRAWS. {@see SheetBookingStripsReader::CODES}
 * are what the sheet reader RECOGNISES in the owner's file: a different thing, never read from here.
 *
 * No row -> the code itself for the mark and an empty meaning, never an invented letter.
 */
final class BoardMarks
{
    /** @var array<string, object>|null rows by code */
    private ?array $rows = null;

    public function mark(BoardMarkKind $kind): string
    {
        $mark = trim((string) ($this->rows()[$kind->value]->mark ?? ''));

        return $mark !== '' ? $mark : $kind->value;
    }

    /** The legend words in the interface language (`ru` for a Russian locale, Ukrainian otherwise; an empty `ru` shows the Ukrainian). */
    public function meaning(BoardMarkKind $kind): string
    {
        $row = $this->rows()[$kind->value] ?? null;
        if ($row === null) {
            return '';
        }
        $ru = trim((string) $row->name_ru);

        return app()->getLocale() === 'ru' && $ru !== '' ? $ru : trim((string) $row->name_uk);
    }

    public function forget(): void
    {
        $this->rows = null;
    }

    /** @return array<string, object> */
    private function rows(): array
    {
        return $this->rows ??= DB::table('board_marks')->get()->keyBy('code')->all();
    }
}
