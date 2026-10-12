<?php

namespace App\Support\Leftovers;

/**
 * P-253: reads DB_DATABASE from /proc/<pid>/environ of every `paratest` / `artisan test` process, because the
 * command line does not show it (tools/test-parallel.sh). A worker's database is `<prefix>_test_<N>`; the prefix
 * is what is returned. Sees only THIS container: a run in a one-off container (`docker compose run`) is not visible
 * here, and the age rule of StalePlan is what covers that.
 */
class ProcLiveRunPrefixes implements LiveRunPrefixes
{
    public function prefixes(array $psLines): ?array
    {
        $out = [];
        foreach (LeftoverReport::testRuns($psLines) as $line) {
            if (! preg_match('/^(\d+)\s/', $line, $m)) {
                return null;
            }
            $env = @file_get_contents("/proc/{$m[1]}/environ");
            if ($env === false) {
                // the process may simply have ended between ps and now; if it is still there, we cannot tell
                if (is_dir("/proc/{$m[1]}")) {
                    return null;
                }

                continue;
            }
            $db = null;
            foreach (explode("\0", $env) as $kv) {
                if (str_starts_with($kv, 'DB_DATABASE=')) {
                    $db = substr($kv, strlen('DB_DATABASE='));
                }
            }
            if ($db === null || $db === '') {
                return null;
            }
            $out[] = preg_replace('/_test_\d+$/', '', $db);
        }

        return array_values(array_unique($out));
    }
}
