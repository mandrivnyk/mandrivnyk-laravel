<?php

namespace App\Support\Migrations;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;

/**
 * P-209: the migrations whose files are in the tree but which the database has not run.
 *
 * The same answer `migrate:status` gives (file names minus the `migrations` table), reached the
 * same way: the migrator's paths plus `database/migrations`.
 *
 * COST. The list is asked for on every admin page, so it is cached: a warm answer costs no query
 * and no directory listing beyond the one that builds the key. The key holds the database name
 * and the hash of the file names, so a new file arriving with a deploy (no event fires then)
 * changes the key and is seen at once; and `MigrationsEnded` (migrate, rollback, from any
 * process sharing the cache) forgets it, so a banner never outlives the migration it was about.
 * The TTL is the last safety net, not the mechanism.
 */
class PendingMigrations
{
    public const TTL_SECONDS = 300;

    public function __construct(private Migrator $migrator, private Cache $cache) {}

    /** @return list<string> migration names, oldest first */
    public function names(): array
    {
        $files = $this->files();

        return $this->cache->remember($this->key($files), self::TTL_SECONDS, fn (): array => $this->compute($files));
    }

    /** The answer without the cache: for the console, where one extra query is nothing. @return list<string> */
    public function fresh(): array
    {
        return $this->compute($this->files());
    }

    /**
     * P-379: the opposite direction: rows of the `migrations` table that have no file in the tree.
     * A fresh database never gets such a row, so it means this database and the repository have
     * parted. Never cached and not part of the banner: it is asked for by the console only, and
     * the cache key above is untouched. @return list<string> migration names, sorted
     */
    public function orphans(): array
    {
        $repository = $this->migrator->getRepository();
        $ran = $repository->repositoryExists() ? $repository->getRan() : [];
        $orphans = array_values(array_diff($ran, array_keys($this->files())));
        sort($orphans);

        return $orphans;
    }

    private function compute(array $files): array
    {
        $repository = $this->migrator->getRepository();
        $ran = $repository->repositoryExists() ? $repository->getRan() : [];

        return array_values(array_diff(array_keys($files), $ran));
    }

    public function forget(): void
    {
        $this->cache->forget($this->key($this->files()));
    }

    /** @return array<string, string> name => path */
    private function files(): array
    {
        return $this->migrator->getMigrationFiles([...$this->migrator->paths(), database_path('migrations')]);
    }

    private function key(array $files): string
    {
        return 'pending-migrations:'.DB::getDatabaseName().':'.md5(implode('|', array_keys($files)));
    }
}
