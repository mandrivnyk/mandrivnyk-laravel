<?php

namespace App\Support\Leftovers;

/**
 * M-16: turns raw facts (database names, `ps` lines, `git status` entries) into
 * what the command prints. Pure functions, no I/O.
 *
 * What this shows are TRACES of work, not the state of an executor. An agent that
 * has hung leaves nothing here: it lives in a shell and leaves no file, no process
 * and no row. The only signal is the repeated "finished" notification (CLAUDE.md,
 * "Повторне «агент завершився» означає, що він висить").
 */
final class LeftoverReport
{
    public const BASE = 'mandrivnyk_app_test';

    /**
     * Group the databases by prefix.
     *
     * A prefix `P` is the database `P` (a serial run) plus `P_test_<N>` (one per
     * parallel process). The shared database and its processes are returned apart.
     *
     * @param  array<string, ?string>  $databases  name => last change
     * @return array{shared: list<string>, prefixes: array<string, array{own: bool, processes: int, changed: ?string}>}
     */
    public static function group(array $databases): array
    {
        $shared = [];
        $prefixes = [];

        foreach ($databases as $name => $changed) {
            $name = (string) $name;
            if ($name === self::BASE || preg_match('/^'.self::BASE.'_test_\d+$/', $name)) {
                $shared[] = $name;

                continue;
            }
            if (! str_starts_with($name, self::BASE.'_')) {
                continue;
            }

            if (preg_match('/^(.+)_test_\d+$/', $name, $m)) {
                $prefix = $m[1];
                $isProcess = true;
            } else {
                $prefix = $name;
                $isProcess = false;
            }

            $prefixes[$prefix] ??= ['own' => false, 'processes' => 0, 'changed' => null];
            $isProcess ? $prefixes[$prefix]['processes']++ : $prefixes[$prefix]['own'] = true;
            if ($changed !== null && ($prefixes[$prefix]['changed'] === null || $changed > $prefixes[$prefix]['changed'])) {
                $prefixes[$prefix]['changed'] = $changed;
            }
        }

        ksort($prefixes);

        return ['shared' => $shared, 'prefixes' => $prefixes];
    }

    /** Whole days between two server-clock stamps; null when unknown. */
    public static function ageDays(?string $changed, string $now): ?int
    {
        if ($changed === null) {
            return null;
        }

        return max(0, (int) floor((strtotime($now) - strtotime($changed)) / 86400));
    }

    /**
     * Lines of `ps -eo pid,etime,args` that are test runs. This process's own
     * line (the leftovers command) never matches: neither phrase is in it.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function testRuns(array $lines): array
    {
        return array_values(array_filter($lines, fn (string $l) => preg_match('/paratest|artisan\s+test\b/', $l) === 1));
    }

    /**
     * `git status --porcelain -z` into [XY, path]. For a rename the new path is
     * kept and the old one (the next token) skipped.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function parseGitStatus(string $z): array
    {
        $tokens = explode("\0", $z);
        $out = [];
        for ($i = 0; $i < count($tokens); $i++) {
            $t = $tokens[$i];
            if (strlen($t) < 4) {
                continue;
            }
            $xy = substr($t, 0, 2);
            $out[] = [$xy, substr($t, 3)];
            if ($xy[0] === 'R' || $xy[0] === 'C' || $xy[1] === 'R' || $xy[1] === 'C') {
                $i++;
            }
        }

        return $out;
    }

    public static function isMigration(string $path): bool
    {
        return str_starts_with($path, 'database/migrations/');
    }
}
