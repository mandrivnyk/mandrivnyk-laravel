<?php

/**
 * P-202: the per-process test databases are made by a STEP, not by luck.
 *
 *   DB_DATABASE=<prefix> php tools/test-databases.php [--check] [processes]
 *
 * `artisan test --parallel` needs `<prefix>` itself (Laravel connects to it to
 * create the rest) and `<prefix>_test_1 … _test_N`. Left to the workers, the
 * first run under a NEW prefix makes them all CREATE/DROP DATABASE at once on a
 * server that does not parallelise DDL and waits for a metadata lock for
 * `lock_wait_timeout` = 86400 s. This script creates what is missing, one
 * database after another, prints each, then opens every one as the application
 * user. Any database it cannot open is named and the exit code is 1, so the run
 * never starts on a half-made set.
 *
 * `--check` creates nothing: it only verifies. It is what shows, after a
 * database was removed, the exact name that is missing.
 *
 * P-565: it also refuses the wrong SERVER (App\Support\Leftovers\TestDatabasePlace): only `mariadb-test`
 * without a word; the working server `mariadb` only with TEST_DB_ON_WORKING_SERVER=yes.
 *
 * Runs inside the `app` container. Never touches `mandrivnyk_app` (the dev
 * database): the prefix must start with `mandrivnyk_app_test`.
 */

use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$check = in_array('--check', $argv, true);
$numeric = array_values(array_filter(array_slice($argv, 1), 'ctype_digit'));
$processes = (int) ($numeric[0] ?? 4);

$config = config('database.connections.'.config('database.default'));
$prefix = (string) $config['database'];

if (! preg_match('/^mandrivnyk_app_test(_[A-Za-z0-9]+)*$/', $prefix)) {
    fwrite(STDERR, "[test-db] REFUSED: prefix '{$prefix}' is not 'mandrivnyk_app_test[_name]'. Set DB_DATABASE.\n");
    exit(2);
}

$place = App\Support\Leftovers\TestDatabasePlace::refusal((string) $config['host'], $prefix, getenv(App\Support\Leftovers\TestDatabasePlace::OPT_IN) ?: null);
if ($place !== null) {
    fwrite(STDERR, "[test-db] REFUSED: {$place}\n");
    exit(2);
}
if ($config['host'] === App\Support\Leftovers\TestDatabasePlace::WORKING_SERVER) {
    fwrite(STDERR, "[test-db] NOTE: on purpose, on the WORKING server '{$config['host']}': the sweep will not clean these (P-565).\n");
}

$names = [$prefix];
for ($n = 1; $n <= $processes; $n++) {
    $names[] = "{$prefix}_test_{$n}";
}

$dsn = fn (?string $db) => "mysql:host={$config['host']};port={$config['port']}".($db ? ";dbname={$db}" : '');
$open = fn (?string $db) => new PDO($dsn($db), $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);

$failed = false;
$started = microtime(true);

try {
    $server = $open(null);
} catch (Throwable $e) {
    fwrite(STDERR, "[test-db] FAILED: cannot connect to the server as '{$config['username']}': {$e->getMessage()}\n");
    exit(1);
}

foreach ($names as $name) {
    $t = microtime(true);
    $state = 'present';

    if (! $check) {
        $exists = $server->prepare('select 1 from information_schema.schemata where schema_name = ?');
        $exists->execute([$name]);

        if (! $exists->fetchColumn()) {
            try {
                $server->exec("create database `{$name}` character set {$config['charset']} collate {$config['collation']}");
                $state = 'created';
            } catch (Throwable $e) {
                fwrite(STDERR, "[test-db] FAILED to create {$name}: {$e->getMessage()}\n");
                $failed = true;

                continue;
            }
        }
    }

    try {
        $open($name)->query('select 1')->fetchColumn();
        printf("[test-db] %-45s %-8s opens as %s (%.2fs)\n", $name, $state, $config['username'], microtime(true) - $t);
    } catch (Throwable $e) {
        fwrite(STDERR, "[test-db] MISSING or unreachable: {$name} — {$e->getMessage()}\n");
        $failed = true;
    }
}

printf("[test-db] %s: %d databases, %.2fs\n", $failed ? 'NOT READY' : 'ready', count($names), microtime(true) - $started);
exit($failed ? 1 : 0);
