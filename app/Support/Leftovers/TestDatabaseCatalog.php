<?php

namespace App\Support\Leftovers;

/**
 * M-16: the list of test databases on the server, and the one write the
 * leftovers command is allowed to make. Behind an interface so that the tests
 * of the refusals can run on an in-memory fake: a test that proves "the shared
 * test database cannot be dropped" must not be able to drop it when the guard
 * is deliberately broken.
 */
interface TestDatabaseCatalog
{
    /**
     * Every database whose name starts with `mandrivnyk_app_test`.
     *
     * @return array<string, ?string> name => last change ('Y-m-d H:i:s', server clock) or null when it has no tables
     */
    public function databases(): array;

    /** Server clock, 'Y-m-d H:i:s'. */
    public function now(): string;

    /** The database this process is connected to. */
    public function current(): string;

    /** Drop exactly this database. The caller has already decided it may. */
    public function drop(string $name): void;
}
