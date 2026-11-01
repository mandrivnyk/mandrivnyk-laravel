<?php

namespace App\Support\Docs;

/**
 * P-586: the numbers of the daily reports, read back OUT of the files they were frozen into.
 *
 * The screen may not recompute them (ADR 0030 §1): a report's numbers describe THAT day, were measured then,
 * and the date is their signature. So the chart reads the committed `docs/daily/*.md` - the very text the page
 * prints beside it - and never git, never the task board.
 *
 * What it reads is the measured block {@see DailyReport::skeleton()} writes:
 *
 *     коміти             193   (39 з кодом, 154 документних)
 *     картки написані     37   P-332, P-333, …
 *     картки закриті      39   P-325, P-326, …
 *
 * A line that carries no number carries NULL, not zero - a day whose journal did not exist says «ПРИЛАДУ НЕМАЄ»,
 * and turning that into a 0 on a chart would be the lie this project keeps hunting (P-510). A reader of the
 * chart must see a gap there, not a floor.
 *
 * Nothing here is written down or cached: ask the files, every time (the same choice as {@see InfoPages}).
 * The one thing that can silently break this class is a change of wording in the writer - so the guard
 * `DailyChartTest` renders a skeleton and reads it back, and goes red the moment the two drift apart.
 */
final class DailyNumbers
{
    /** The labels of the measured block, as the writer prints them. */
    private const COMMITS = 'коміти';

    private const WRITTEN = 'картки написані';

    private const CLOSED = 'картки закриті';

    /**
     * One day, read from the text of its report.
     *
     * @return array{commits: ?int, code: ?int, docs: ?int, written: ?int, closed: ?int}
     */
    public static function of(string $text): array
    {
        $commits = self::number($text, self::COMMITS);
        [$code, $docs] = self::halves($text);

        return [
            'commits' => $commits,
            'code' => $code,
            'docs' => $docs,
            'written' => self::number($text, self::WRITTEN),
            'closed' => self::number($text, self::CLOSED),
        ];
    }

    /**
     * Every day that has a report, oldest first - the order a time axis needs.
     *
     * @param  list<array{date: string, title: string, path: string}>  $reports  newest first, as the page lists them
     * @return list<array{date: string, title: string, commits: ?int, code: ?int, docs: ?int, written: ?int, closed: ?int}>
     */
    public static function series(array $reports): array
    {
        $days = [];
        foreach (array_reverse($reports) as $report) {
            $text = @file_get_contents($report['path']);
            if ($text === false) {
                continue;
            }
            $days[] = ['date' => $report['date'], 'title' => $report['title'], ...self::of($text)];
        }

        return $days;
    }

    /**
     * The number after a label.
     *
     * A DASH is a zero, not an absence: `skeleton()` prints «  —» exactly when the day's list of cards is empty,
     * which is a measurement and not a silence. Reading it as null would draw a gap where the truth is a floor -
     * the same lie, upside down, that P-587 had to take out of the runs line.
     *
     * Null is kept for the real silence: a label that is not there at all, or a line that says something else
     * («журналу прогонів тоді ще не існувало»). A reader must see a GAP there, never a zero.
     */
    private static function number(string $text, string $label): ?int
    {
        if (preg_match('~^'.preg_quote($label, '~').'\s+(\d+|—)~mu', $text, $m) !== 1) {
            return null;
        }

        return $m[1] === '—' ? 0 : (int) $m[1];
    }

    /**
     * The two halves of the commits line - «(39 з кодом, 154 документних)». They are a statement about the same
     * day and are read together: a line that has one and not the other is not a shape the writer makes.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private static function halves(string $text): array
    {
        if (preg_match('~^'.preg_quote(self::COMMITS, '~').'\s+\d+\s+\((\d+) з кодом, (\d+) документних\)~mu', $text, $m) !== 1) {
            return [null, null];
        }

        return [(int) $m[1], (int) $m[2]];
    }
}
