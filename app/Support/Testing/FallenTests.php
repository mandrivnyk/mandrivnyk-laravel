<?php

namespace App\Support\Testing;

/**
 * P-511: the names of the tests a red run left behind.
 *
 * Until this card the run log said how many tests fell and never which ones, so a red run
 * could not be investigated once it had passed: the next run of the same tree was green and
 * the trace was gone. Measured by the owner on 27.10 over 1 285 log lines - 352 full runs,
 * 34 of them red, 33 of those with exactly ONE test down. That is not someone writing code;
 * that is a test leaning on something nobody named.
 *
 * A parallel run prints plain ParaTest/PHPUnit output, not Collision's: failures arrive in
 * numbered sections ("There was 1 error:", "There were 2 failures:"). Only those two kinds of
 * section are read. Risky tests, warnings and runner deprecations use the very same numbering
 * and are NOT failures - counting them would make a green run look red.
 */
final class FallenTests
{
    /** How many names go into one log line before the rest becomes a number. */
    public const LIMIT = 10;

    /** The sections whose numbered entries are tests that fell. */
    private const FAILING = '~^There (?:was|were) \d+ (?:error|failure)s?:$~';

    /**
     * Other sections and the final summary. PHPUnit numbers risky tests, warnings and
     * deprecations exactly like failures, so a section has to END somewhere explicit.
     */
    private const NOT_FAILING = '~^(?:There (?:was|were) \d+ |ERRORS!|FAILURES!|WARNINGS!|OK |OK$|No tests executed|Tests: )~';

    /** @return list<string> the names as PHPUnit printed them, in order, without repeats */
    public static function names(string $output): array
    {
        $names = [];
        $inside = false;

        foreach (preg_split('~\r\n|\n|\r~', self::plain($output)) ?: [] as $line) {
            if (preg_match(self::FAILING, $line)) {
                $inside = true;

                continue;
            }
            if (preg_match(self::NOT_FAILING, $line)) {
                $inside = false;

                continue;
            }
            if (! $inside) {
                continue;
            }
            // `1) Tests\Feature\FooTest::test_bar`, and with a provider `… with data set #0`.
            if (preg_match('~^\d+\) (\S+::\S+.*)$~', $line, $m)) {
                $name = trim(str_replace(["\t", ','], [' ', ' '], $m[1]));
                if ($name !== '' && ! in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * The eleventh field of a run-log line: the names, comma-separated, at most {@see LIMIT}
     * of them. A log line is a line, not a page - a run that fell over in fifty places says
     * the first ten and counts the rest.
     */
    public static function logField(string $output): string
    {
        $names = self::names($output);
        if ($names === []) {
            return '';
        }

        $rest = count($names) - self::LIMIT;
        if ($rest > 0) {
            $names = array_slice($names, 0, self::LIMIT);
            $names[] = '…ще '.$rest;
        }

        return implode(', ', $names);
    }

    /** @return list<string> the names back out of a log line's eleventh field */
    public static function fromLogField(string $field): array
    {
        $names = [];
        foreach (explode(',', $field) as $part) {
            $part = trim($part);
            if ($part !== '' && ! str_starts_with($part, '…ще ')) {
                $names[] = $part;
            }
        }

        return $names;
    }

    /** Colour codes are stripped by the wrapper already; doing it here too costs nothing. */
    private static function plain(string $output): string
    {
        return (string) preg_replace('~\x1b\[[0-9;]*m~', '', $output);
    }
}
