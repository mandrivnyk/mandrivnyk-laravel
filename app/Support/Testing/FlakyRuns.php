<?php

namespace App\Support\Testing;

/**
 * P-511: what the run journal now knows about red FULL runs.
 *
 * The interesting runs are the full ones. Of the journal's red runs 149 had fewer than fifty
 * tests - that is development: you write a test, it is red, that is how it is supposed to go.
 * A full suite does not fall over one test because somebody is writing code; it falls over one
 * test when that test leans on something nobody named - an order, a clock, a neighbour in the
 * same process.
 *
 * Three states are kept apart on purpose, because they are three different sentences:
 *   named   - the row has an eleventh field with names in it;
 *   green   - the row has an empty eleventh field, so the run passed;
 *   unnamed - the row has ten fields, so it was written before this card and NO name exists
 *             for it. Those rows are not rewritten and not counted as green.
 */
final class FlakyRuns
{
    /** A run with at least this many tests is a full one (the owner's own measure, 27.10). */
    public const FULL_FROM = 4000;

    /**
     * @return array{
     *     state: 'unknown'|'known', path: string, rows: int, full: int, red: int,
     *     named: int, unnamed: int, tests: array<string, array{count: int, days: list<string>}>
     * }
     */
    public static function of(string $path, int $fullFrom = self::FULL_FROM, ?string $since = null): array
    {
        $answer = [
            'state' => 'unknown', 'path' => $path, 'rows' => 0, 'full' => 0, 'red' => 0,
            'named' => 0, 'unnamed' => 0, 'tests' => [],
        ];

        if (! is_readable($path)) {
            return $answer;
        }
        $answer['state'] = 'known';

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $cells = explode("\t", $line);
            $day = substr((string) ($cells[0] ?? ''), 0, 10);
            if (! preg_match('~^\d{4}-\d{2}-\d{2}$~', $day) || ($since !== null && $day < $since)) {
                continue;
            }
            // P-522: a row of the GATE (tools/verify.sh) is not a run of tests; it has no count to judge.
            if (($cells[2] ?? '') === 'gate') {
                continue;
            }
            $answer['rows']++;

            if (! preg_match('~^\d+$~', (string) ($cells[4] ?? '')) || (int) $cells[4] < $fullFrom) {
                continue;
            }
            $answer['full']++;

            if (($cells[9] ?? 'ok') === 'ok') {
                continue;
            }
            $answer['red']++;

            // Ten fields means the row is older than this card: there are no names to be had,
            // and an empty eleventh field would claim the run was green.
            if (! array_key_exists(10, $cells)) {
                $answer['unnamed']++;

                continue;
            }
            $answer['named']++;

            foreach (FallenTests::fromLogField($cells[10]) as $name) {
                $answer['tests'][$name]['count'] = ($answer['tests'][$name]['count'] ?? 0) + 1;
                $days = $answer['tests'][$name]['days'] ?? [];
                if (! in_array($day, $days, true)) {
                    $days[] = $day;
                }
                $answer['tests'][$name]['days'] = $days;
            }
        }

        uasort($answer['tests'], fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return $answer;
    }
}
