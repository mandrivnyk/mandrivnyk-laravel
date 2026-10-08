<?php

namespace App\Support\Leftovers;

use Illuminate\Support\Facades\DB;

/** Reads `information_schema` (a SELECT) and drops one named database on request. */
class MariaDbTestDatabases implements TestDatabaseCatalog
{
    public function databases(): array
    {
        $names = [];
        foreach (DB::select('select schema_name as n from information_schema.schemata') as $row) {
            if (str_starts_with($row->n, LeftoverReport::BASE)) {
                $names[$row->n] = null;
            }
        }

        $rows = DB::select('select table_schema as s, max(coalesce(update_time, create_time)) as u, max(create_time) as c from information_schema.tables group by table_schema');
        foreach ($rows as $row) {
            if (array_key_exists($row->s, $names)) {
                $names[$row->s] = max((string) $row->u, (string) $row->c) ?: null;
            }
        }

        ksort($names);

        return $names;
    }

    public function now(): string
    {
        return (string) DB::selectOne('select now() as n')->n;
    }

    public function current(): string
    {
        return (string) DB::getDatabaseName();
    }

    public function drop(string $name): void
    {
        // The name has passed DropPlan, which allows only [A-Za-z0-9_].
        DB::statement('drop database `'.$name.'`');
    }
}
