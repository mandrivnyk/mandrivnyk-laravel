<?php

namespace App\Support\Leftovers;

/**
 * P-253: where the bulk sweep may stand, judged by what the connection really is (P-218): the server AND the
 * database, both named in the refusal. A test server is `mariadb-test` (memory) or `mariadb` (disk); the
 * connection must be opened on a test database. The dev database `mandrivnyk_app` is on the same disk server
 * as the leftovers, so the host alone says nothing; the legacy server is none of these.
 * There is no flag that lifts this.
 */
final class SweepPlace
{
    /** @var list<string> */
    public const TEST_SERVERS = ['mariadb-test', 'mariadb'];

    public static function refusal(string $host, string $database): ?string
    {
        if (! in_array($host, self::TEST_SERVERS, true)) {
            return "сервер «{$host}» не тестовий (дозволені: ".implode(', ', self::TEST_SERVERS)."); база підключення «{$database}».";
        }
        if ($database !== LeftoverReport::BASE && ! str_starts_with($database, LeftoverReport::BASE.'_')) {
            return "підключення відкрите на базі «{$database}» (сервер «{$host}»), а не на тестовій «".LeftoverReport::BASE.'…». Запускай із -e DB_DATABASE='.LeftoverReport::BASE.' і -e DB_HOST=<тестовий сервер>.';
        }

        return null;
    }
}
