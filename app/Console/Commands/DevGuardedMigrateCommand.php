<?php

namespace App\Console\Commands;

use Illuminate\Database\Console\Migrations\MigrateCommand as BaseMigrateCommand;
use Symfony\Component\Process\Process;

/**
 * docs/tasks/M-15-migrate-path-only.md: on the dev database `migrate` runs only
 * with `--path`.
 *
 * `migrate` with no arguments applies every pending migration lying in the
 * directory, and it neither asks nor can ask whose they are. Twice on
 * 2026-10-04 that carried another agent's unfinished migration onto dev
 * alongside the intended one — the second time hours after the rule about the
 * shared tree had been written into CLAUDE.md by the very session that then
 * broke it. So the answer is not more care: a rule needs remembering exactly
 * when attention is elsewhere, which is why the board kept drifting until M-01
 * made it generated.
 *
 * The test databases are untouched. There the tree is dirty by definition —
 * an agent is writing its migration right now — and a run pinned to
 * `mandrivnyk_app_test…` works as it always did.
 *
 * No escape hatch, deliberately: a flag that switches the guard off switches it
 * off for good. Naming the file is the whole point, and it costs one argument.
 *
 * P-441, what changed and why. The rehearsal of the deployment (P-437) found two things.
 *
 * 1. The guard judges the database NAME, and production's database is called
 *    `mandrivnyk_app` too (.env.production.example), i.e. exactly like dev. So on the
 *    production server a plain `migrate --force` was refused, and the deployment steps had
 *    to carry a ritual (`--path=database/migrations`). Now `APP_ENV=production` lifts the
 *    guard. This is NOT the escape hatch refused above, and the difference is the whole
 *    point: a flag is something a person types to get past the guard on the machine in
 *    front of them, at the moment the guard is in the way, so it is available exactly where
 *    the guard exists to protect. The environment is a property of the machine, set once in
 *    its `.env` (dev has APP_ENV=local, and nothing in the workflow sets it otherwise), so
 *    a dev session never finds it in its way and never has a reason to reach for it. The name
 *    cannot decide here, because it is the same in both places; the environment is the only
 *    signal that is not. Residual risk, stated rather than hidden: `APP_ENV=production php
 *    artisan migrate` typed by hand on dev would pass. That is a deliberate act with a
 *    different name, not the forgotten-attention case this guard exists for.
 *
 *    When the two disagree: the test prefix is judged first and stays unguarded in any
 *    environment (production environment + test-named database changes nothing). A
 *    non-production environment with a non-test name stays guarded (staging, local, dev).
 *    So the environment can only ever relax the guard where the name would have refused.
 *
 * 2. The guard accepted any non-empty `--path`, but `--path=database/migrations` applies
 *    EXACTLY every pending migration — the very thing it was written to stop. The form
 *    satisfied the letter and defeated the purpose, and the deployment document would have
 *    handed it to dev as the blessed command. Now a `--path` that is a directory (the
 *    migrations directory in any spelling: relative, absolute, trailing slash, `./`) is
 *    refused on a guarded database just like no path at all. Named files, alone or several,
 *    pass as before. Any directory is refused, not only the migrations one: a directory is
 *    "everything in it", whoever wrote it, and none other is ever used.
 */
class DevGuardedMigrateCommand extends BaseMigrateCommand
{
    /**
     * M-11: every test database lives under this prefix — the shared one and
     * every per-runner and per-process database beneath it. Anything else is
     * dev, the reference database with real data in it.
     */
    public const TEST_PREFIX = 'mandrivnyk_app_test';

    public function handle()
    {
        $database = (string) $this->laravel['db']->connection($this->option('database'))->getDatabaseName();

        if (self::isGuarded($database) && ! $this->laravel->environment('production') && ! $this->namesOnlyFiles()) {
            $this->components->error("Відмова: на dev-базі ({$database}) `migrate` виконується лише з --path.");
            $this->line('  Без нього приїдуть УСІ незастосовані міграції, зокрема чужі незакомічені.');
            $this->line('  --path на всю теку (напр. database/migrations) — те саме, що без нього: він теж не приймається.');
            $this->line('  Накотіть названу: <options=bold>php artisan migrate --path=database/migrations/<файл>.php</>');
            $this->line('  Тестова база цього не стосується: DB_DATABASE='.self::TEST_PREFIX.'… працює як працювала.');

            $loose = $this->uncommittedPending((string) config('migrate_guard.repository', base_path()));
            if ($loose !== []) {
                $this->newLine();
                $this->line('  Незастосовані міграції, яких ще немає в git — саме від них це й уберегло:');
                foreach ($loose as $file) {
                    $this->line("    {$file}");
                }
            }

            return 1;
        }

        return parent::handle();
    }

    /**
     * P-441: true when `--path` is given and every entry is a file, not a directory.
     * A directory means "everything in it", which is what the guard refuses; the
     * check is on what the path resolves to, so `./database/migrations/`, an absolute
     * path with `--realpath` and a path with `..` in it are all caught alike.
     * An entry that does not resolve is not a directory, so it passes and fails later
     * in the migrator, which applies nothing for a path that does not exist.
     */
    private function namesOnlyFiles(): bool
    {
        $paths = (array) $this->option('path');

        if ($paths === []) {
            return false;
        }

        foreach ($paths as $path) {
            $full = $this->option('realpath') || str_starts_with((string) $path, '/')
                ? (string) $path
                : $this->laravel->basePath((string) $path);

            if (is_dir($full)) {
                return false;
            }
        }

        return true;
    }

    /** True when this database is not a test one, i.e. it is dev. */
    public static function isGuarded(string $database): bool
    {
        return ! str_starts_with($database, self::TEST_PREFIX);
    }

    /**
     * Pending migration files that git does not know about yet. Informative
     * only: the refusal stands whether or not git can answer, because a
     * committed migration of someone else's unfinished card is just as
     * unwelcome on dev as an uncommitted one (M-14 put git in the container).
     *
     * P-229: the repository to ask is a parameter, defaulting to the application's own
     * tree. A test points `migrate_guard.repository` at a throwaway git repository, so
     * it never has to write into the real `database/migrations/`, which every parallel
     * worker reads.
     *
     * @return list<string>
     */
    private function uncommittedPending(string $repository): array
    {
        $process = new Process(
            ['git', 'status', '--porcelain', '--untracked-files=all', '--', 'database/migrations'],
            $repository, null, null, 10
        );

        try {
            $process->run();
        } catch (\Throwable) {
            return [];
        }

        if (! $process->isSuccessful()) {
            return [];
        }

        return self::parseStatus($process->getOutput());
    }

    /**
     * The migration files named by `git status --porcelain`. Separate so it can be
     * checked against known output instead of against whatever the tree happens to
     * hold while the test runs.
     *
     * @return list<string>
     */
    public static function parseStatus(string $output): array
    {
        $files = [];
        foreach (explode("\n", trim($output)) as $line) {
            if (strlen($line) < 4) {
                continue;
            }
            $path = trim(substr($line, 2));
            // Scoped here as well as in the git invocation: a method that is right only
            // because of its caller's arguments is a trap for the next caller.
            if (str_starts_with($path, 'database/migrations/') && str_ends_with($path, '.php')) {
                $files[] = $path;
            }
        }

        sort($files);

        return array_values(array_unique($files));
    }
}
