<?php

namespace App\Support\Leftovers;

/**
 * P-565: where a test database may be CREATED, judged by the SERVER as well as the name.
 *
 * `tools/test-databases.php` has always refused a wrong NAME. The reverse was missing: a right name on the
 * wrong server. The name and the host are two variables, and forgetting the second is silent - on 29.10
 * `-e DB_DATABASE=mandrivnyk_app_test_diag` without `-e DB_HOST=…` laid a database on the working server,
 * where the sweep ({@see SweepPlace}) never goes, and 52 of them had gathered there in three weeks.
 *
 * So: `mariadb-test` is the one place a test database is made without a word. The working server `mariadb`
 * is possible, but only when the caller SAYS so (env {@see self::OPT_IN}=yes); `tools/test-parallel.sh`
 * says it for `TEST_DB_HOST=mariadb`, which is already a deliberate choice. Any other host is refused with
 * no way round. The sweep is untouched: it still refuses everything but a test server.
 */
final class TestDatabasePlace
{
    public const TEST_SERVER = 'mariadb-test';

    public const WORKING_SERVER = 'mariadb';

    public const OPT_IN = 'TEST_DB_ON_WORKING_SERVER';

    /** Names BOTH: the database (prefix) and the server. */
    public static function refusal(string $host, string $prefix, ?string $optIn): ?string
    {
        if ($host === self::TEST_SERVER) {
            return null;
        }
        if ($host === self::WORKING_SERVER) {
            if ($optIn === 'yes') {
                return null;
            }

            return "the test database '{$prefix}' would be created on the WORKING server '{$host}', not on the test server '".self::TEST_SERVER."'. "
                .'The name was given, the host was not (DB_HOST). Pass -e DB_HOST='.self::TEST_SERVER.', or choose the working server on purpose: '
                .'TEST_DB_HOST='.self::WORKING_SERVER.' tools/test-parallel.sh … (or '.self::OPT_IN.'=yes).';
        }

        return "the test database '{$prefix}' may be created only on '".self::TEST_SERVER."' (or, on purpose, on '".self::WORKING_SERVER."'); '{$host}' is neither.";
    }
}
