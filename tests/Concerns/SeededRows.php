<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * P-500: the rows that migrations seed, as the schema dump has them, against the rows a database holds now.
 *
 * Why this exists. Every worker's database is loaded from `database/schema/mariadb-schema.sql`, which carries
 * seventeen seeded rows (P-497). Tests that run migrations cannot use `RefreshDatabase` - DDL commits in
 * MariaDB - so what such a test writes stays in the worker's database for every test that runs there next.
 * While whole files were dealt out in order, the polluter's neighbour in the file happened to put the row
 * back and nothing showed. Deal the tests out one by one and the neighbour is elsewhere: a page then prints
 * 35 % of a deposit instead of the seeded 50. This class says so at the moment it happens, and names the
 * table, instead of leaving it to whichever unrelated test reads the value next.
 *
 * The expected side is the dump itself, loaded into scratch TEMPORARY tables of the live tables' shape - not
 * a list of values written a second time here. A temporary table is not a DDL that commits, so this is safe
 * inside a `RefreshDatabase` transaction too. Timestamps are left out: a table that a migration re-creates
 * is seeded again with the time of that run.
 */
final class SeededRows
{
    /** the tables the seven seeding migrations write; the same list as tools/schema-dump.sh */
    public const TABLES = [
        'board_marks', 'order_number_lock', 'roles', 'role_powers',
        'rental_shop_setting_translations', 'order_status_labels', 'rental_shop_settings',
    ];

    private const IGNORED_COLUMNS = ['created_at', 'updated_at'];

    /** @var array<string, string>|null table => the INSERT statement of the dump */
    private static ?array $statements = null;

    /**
     * @return list<string> one line per difference; empty when the database holds exactly what the dump seeds
     */
    public static function differences(): array
    {
        $lines = [];

        foreach (self::TABLES as $table) {
            $live = self::rowsOf($table);
            $expected = self::expected($table);

            foreach (array_diff($expected, $live) as $row) {
                $lines[] = "{$table}: the dump seeds this row and the database does not hold it: {$row}";
            }
            foreach (array_diff($live, $expected) as $row) {
                $lines[] = "{$table}: the database holds this row and the dump does not seed it: {$row}";
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function expected(string $table): array
    {
        $scratch = 'p500_seeded_'.$table;
        $statement = self::statements()[$table]
            ?? throw new \RuntimeException("tests/Concerns/SeededRows: the dump has no INSERT for `{$table}`; was it regenerated without the seeded rows?");

        DB::statement("drop temporary table if exists `{$scratch}`");
        DB::statement("create temporary table `{$scratch}` like `{$table}`");

        try {
            DB::unprepared(preg_replace('/^INSERT INTO `'.$table.'`/', 'INSERT INTO `'.$scratch.'`', $statement, 1));

            return self::rowsOf($scratch);
        } finally {
            DB::statement("drop temporary table if exists `{$scratch}`");
        }
    }

    /** @return list<string> */
    private static function rowsOf(string $table): array
    {
        $rows = array_map(function ($row) {
            $row = (array) $row;
            foreach (self::IGNORED_COLUMNS as $column) {
                unset($row[$column]);
            }
            ksort($row);

            return json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }, DB::select("select * from `{$table}`"));

        sort($rows);

        return $rows;
    }

    /** @return array<string, string> */
    private static function statements(): array
    {
        if (self::$statements !== null) {
            return self::$statements;
        }

        $found = [];
        $current = null;
        $table = null;

        foreach (preg_split('/\r?\n/', (string) file_get_contents(database_path('schema/mariadb-schema.sql'))) as $line) {
            if ($current === null && preg_match('/^INSERT INTO `(\w+)`/', $line, $m) && in_array($m[1], self::TABLES, true)) {
                $current = '';
                $table = $m[1];
            }

            if ($current !== null) {
                $current .= $line."\n";

                if (str_ends_with($line, ');')) {
                    $found[$table] = $current;
                    $current = null;
                }
            }
        }

        return self::$statements = $found;
    }
}
