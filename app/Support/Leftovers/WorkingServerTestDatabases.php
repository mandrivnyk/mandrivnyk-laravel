<?php

namespace App\Support\Leftovers;

use PDO;
use Throwable;

/** P-565: a class, not a static, so that a test of the report can put a number in its place. */
class WorkingServerTestDatabases
{
    /**
     * P-565: how many test databases lie on the working server, asked through the application's own
     * credentials with the HOST replaced. null when the server cannot be asked (not «0»).
     */
    public function count(): ?int
    {
        try {
            $c = config('database.connections.'.config('database.default'));
            $pdo = new PDO('mysql:host='.TestDatabasePlace::WORKING_SERVER.';port='.$c['port'], $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
            $n = $pdo->query("select count(*) from information_schema.schemata where schema_name like 'mandrivnyk\\_app\\_test%' and schema_name <> '".LeftoverReport::BASE."'")->fetchColumn();

            return (int) $n;
        } catch (Throwable) {
            return null;
        }
    }
}
