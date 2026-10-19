<?php

namespace App\Console\Commands;

use App\Support\Leftovers\DropPlan;
use App\Support\Leftovers\LeftoverReport;
use App\Support\Leftovers\LiveRunPrefixes;
use App\Support\Leftovers\MariaDbTestDatabases;
use App\Support\Leftovers\ProcLiveRunPrefixes;
use App\Support\Leftovers\RunEnvironment;
use App\Support\Leftovers\StalePlan;
use App\Support\Leftovers\SweepPlace;
use App\Support\Leftovers\SystemRunEnvironment;
use App\Support\Leftovers\TestDatabaseCatalog;
use App\Support\Migrations\PendingMigrations;
use Illuminate\Console\Command;

/**
 * docs/tasks/M-16-leftovers-of-a-run.md: what the agents' runs left behind, in
 * one call instead of `ps`, `SHOW DATABASES` and `git status` in three places.
 *
 * By default it only reads. Writes are two. `--stale --apply` (P-253): every prefix whose newest change is older
 * than a named age, never the shared database, never a prefix a running test stands on, only on a test server
 * (SweepPlace); without `--apply` it prints the plan. And `--drop=<prefix>`: one exact prefix
 * named by a person, confirmed, never by pattern, never by age, and never the
 * shared `mandrivnyk_app_test` (see DropPlan). It is not part of
 * `docs:tasks:check`, it blocks nothing (exit 0 when it only shows), and it has
 * no schedule: cleaning up is a human action.
 *
 * Lives in `app/Console/Commands`, which Laravel discovers by itself.
 */
class RunsLeftoversCommand extends Command
{
    protected $signature = 'runs:leftovers
        {--drop= : Drop ONE test-database prefix, named in full, with its _test_<N> process databases. Asks first. Never a pattern; never mandrivnyk_app_test.}
        {--yes : Do not ask for confirmation of --drop}
        {--stale : P-253: show the prefixes older than --older-than hours that would be removed. Removes nothing without --apply.}
        {--older-than= : With --stale: minimum age in hours of the newest change in a prefix (default 24, at least 1)}
        {--apply : With --stale: really drop what the plan shows}';

    protected $description = 'Show what test runs left behind: database prefixes, running test processes, uncommitted changes (migrations apart), migrations not yet run. Changes nothing unless --drop=<prefix> is given.';

    public function handle(): int
    {
        $catalog = app()->bound(TestDatabaseCatalog::class) ? app(TestDatabaseCatalog::class) : new MariaDbTestDatabases;
        $env = app()->bound(RunEnvironment::class) ? app(RunEnvironment::class) : new SystemRunEnvironment;

        $drop = $this->option('drop');
        if ($this->option('stale')) {
            if ($drop !== null && $drop !== '') {
                $this->error('Відмова: --drop (один префікс) і --stale (гуртом) разом не вживаються.');

                return self::FAILURE;
            }

            return $this->stale($catalog, $env);
        }
        if ($this->option('apply') || $this->option('older-than') !== null) {
            $this->error('Відмова: --apply і --older-than мають сенс лише разом із --stale.');

            return self::FAILURE;
        }
        if ($drop !== null && $drop !== '') {
            return $this->drop((string) $drop, $catalog, $env);
        }

        $this->databases($catalog);
        $this->newLine();
        $this->runs($env);
        $this->newLine();
        $this->tree($env);
        $this->newLine();
        $this->migrations();
        $this->newLine();
        $this->line('Чого ця команда не вміє: вона показує СЛІДИ роботи, а не СТАН ВИКОНАВЦЯ. Агент, що завис, у ній не видно:');
        $this->line('він живе в оболонці й не лишає ні файлу, ні процесу, ні рядка в базі. Єдиний сигнал — повторне сповіщення про');
        $this->line('завершення, а процес тоді такий: звіт на руках і закомічений — зупиняти агента (CLAUDE.md). «Чисто» тут не');
        $this->line('значить «ніхто не працює». Чий префікс — теж невідомо: відповідності префікса до сесії ніде немає.');

        return self::SUCCESS;
    }

    private function databases(TestDatabaseCatalog $catalog): void
    {
        $databases = $catalog->databases();
        $report = LeftoverReport::group($databases);
        $now = $catalog->now();

        $this->line('== Тестові бази ==');
        $this->line(sprintf(
            'Спільна база збірки (не чіпається, її перестворює кожен прогін): %d баз (%s).',
            count($report['shared']), $report['shared'] === [] ? '—' : implode(', ', $report['shared']),
        ));

        $processDbs = array_sum(array_column($report['prefixes'], 'processes'));
        $this->line(sprintf('Префіксів: %d; процесних баз під ними: %d; усього баз «%s*»: %d.',
            count($report['prefixes']), $processDbs, LeftoverReport::BASE, count($databases)));

        if ($report['prefixes'] === []) {
            return;
        }

        $rows = [];
        foreach ($report['prefixes'] as $prefix => $info) {
            $age = LeftoverReport::ageDays($info['changed'], $now);
            $rows[] = [
                $prefix,
                $info['own'] ? 'є' : 'немає',
                $info['processes'],
                $info['changed'] ?? '—',
                $age === null ? '—' : $age.' д',
            ];
        }
        $this->table(['Префікс', 'Власна база', 'Процесних баз', 'Остання зміна (годинник сервера)', 'Давність'], $rows);
        $this->line('Давність нічого не каже про покинутість: сесія на ПК може тримати свій префікс тижнями.');
        $this->line('Видалити один: php artisan runs:leftovers --drop=<префікс повністю>');
        $this->line('Видалити старе гуртом (спершу план): php artisan runs:leftovers --stale [--older-than=<годин>] [--apply]');
    }

    private function runs(RunEnvironment $env): void
    {
        $this->line('== Прогони в контейнері ==');
        $lines = $env->processes();
        if ($lines === null) {
            $this->warn('Не вдалося виконати ps: про прогони нічого сказати не можна.');

            return;
        }
        $runs = LeftoverReport::testRuns($lines);
        if ($runs === []) {
            $this->line('paratest і artisan test зараз не йдуть: контейнер тихий.');

            return;
        }
        $this->warn(sprintf('Іде прогін: %d процес(ів) paratest / artisan test. Тестів не запускай, доки не скінчиться.', count($runs)));
        foreach ($runs as $line) {
            $this->line('    '.mb_strimwidth($line, 0, 150, '…'));
        }
    }

    private function tree(RunEnvironment $env): void
    {
        $this->line('== Дерево ==');
        $status = $env->gitStatus();
        if ($status === null) {
            $this->warn('git недоступний: про незакомічені зміни нічого сказати не можна.');

            return;
        }
        if ($status === []) {
            $this->line('Незакомічених змін немає.');

            return;
        }

        $migrations = array_values(array_filter($status, fn ($e) => LeftoverReport::isMigration($e[1])));
        $others = array_values(array_filter($status, fn ($e) => ! LeftoverReport::isMigration($e[1])));

        $this->line(sprintf('Незакомічених змін: %d (з них міграцій: %d).', count($status), count($migrations)));
        if ($migrations !== []) {
            $this->warn('Незакомічені міграції — вони приїдуть на dev разом із чужими, якщо накотити без --path (M-15):');
            foreach ($migrations as [$xy, $path]) {
                $this->line(sprintf('    %s %s%s', $xy, $path, $xy === '??' ? '  (нова, не під git)' : ''));
            }
        } else {
            $this->line('Незакомічених міграцій немає.');
        }
        foreach (array_slice($others, 0, 30) as [$xy, $path]) {
            $this->line("    {$xy} {$path}");
        }
        if (count($others) > 30) {
            $this->line('    … і ще '.(count($others) - 30));
        }
    }

    /** P-209: migrations whose files are in the tree but which this database has not run (what `migrate:status` calls Pending). */
    private function migrations(): void
    {
        $this->line('== Міграції ==');
        try {
            $pending = app(PendingMigrations::class)->fresh();
            $orphans = app(PendingMigrations::class)->orphans();
        } catch (\Throwable $e) {
            $this->warn('Не вдалося прочитати таблицю migrations: про міграції нічого сказати не можна.');

            return;
        }

        $this->line(sprintf('Рядків migrations без файла: %d. Файлів, не накочених: %d. Нуль і нуль — гаразд.', count($orphans), count($pending)));
        if ($pending === []) {
            $this->line('Ненакочених міграцій немає.');
        } else {
            $this->warn(sprintf('Ненакочених міграцій: %d. Екрани, що спираються на них, дадуть помилку, поки їх не накотять (на dev — лише з --path, M-15):', count($pending)));
            foreach ($pending as $name) {
                $this->line('    '.$name);
            }
        }
        if ($orphans !== []) {
            $this->warn('P-379: рядки без файла — база й репозиторій розійшлися (свіжа база такого рядка не дістане). Команда їх не прибирає:');
            foreach ($orphans as $name) {
                $this->line('    '.$name);
            }
        }
    }

    /** P-253: the bulk sweep. Plan by default; drops only with --apply; see StalePlan and SweepPlace for the rules. */
    private function stale(TestDatabaseCatalog $catalog, RunEnvironment $env): int
    {
        $host = (string) config('database.connections.'.config('database.default').'.host');
        $refusal = SweepPlace::refusal($host, $catalog->current());
        if ($refusal !== null) {
            $this->error('Відмова: '.$refusal);

            return self::FAILURE;
        }

        $raw = $this->option('older-than');
        $hours = $raw === null || $raw === '' ? StalePlan::DEFAULT_HOURS : $raw;
        if (! is_numeric($hours) || (string) (int) $hours !== (string) $hours || (int) $hours < 1) {
            $this->error("Відмова: --older-than — ціле число годин, не менше 1; отримано «{$hours}».");

            return self::FAILURE;
        }
        $hours = (int) $hours;

        $lines = $env->processes();
        $liveFinder = app()->bound(LiveRunPrefixes::class) ? app(LiveRunPrefixes::class) : new ProcLiveRunPrefixes;
        $live = $lines === null ? null : $liveFinder->prefixes($lines);

        $plan = StalePlan::for($catalog->databases(), $catalog->now(), $hours, $catalog->current(), $live);

        $this->line(sprintf('Сервер «%s», підключення «%s». Префікси старші за %d год.', $host, $catalog->current(), $hours));
        foreach ($plan->take as $t) {
            $this->line(sprintf('    %-50s %2d баз, остання зміна %s (%d год)', $t['prefix'], count($t['databases']), $t['changed'], $t['hours']));
        }
        $this->line(sprintf('До видалення: %d префіксів, %d баз.', count($plan->take), $plan->databaseCount()));
        foreach ($plan->skipped as $prefix => $why) {
            $this->line("    лишається {$prefix}: {$why}");
        }
        if ($plan->liveUnknown) {
            $this->warn('Не вдалося визначити, під яким префіксом іде прогін (або ps недоступний): гуртом нічого не видаляється.');
        }

        if (! $this->option('apply')) {
            $this->line('План. Нічого не видалено; щоб видалити, додай --apply.');

            return self::SUCCESS;
        }
        if ($plan->liveUnknown) {
            return self::FAILURE;
        }

        foreach ($plan->take as $t) {
            foreach ($t['databases'] as $name) {
                $catalog->drop($name);
            }
        }
        $this->line('Видалено: '.$plan->databaseCount().' баз.');

        return self::SUCCESS;
    }

    private function drop(string $prefix, TestDatabaseCatalog $catalog, RunEnvironment $env): int
    {
        $plan = DropPlan::for($prefix, $catalog->databases(), $catalog->current());
        if ($plan->refusal !== null) {
            $this->error('Відмова: '.$plan->refusal);

            return self::FAILURE;
        }

        $running = LeftoverReport::testRuns($env->processes() ?? []);
        if ($running !== []) {
            $this->warn('Увага: у контейнері йде прогін, а чий він префікс — невідомо. Якщо це «'.$prefix.'», його бази зникнуть під ним.');
        }

        $this->line('Буде видалено '.count($plan->databases).' баз:');
        foreach ($plan->databases as $name) {
            $this->line('    '.$name);
        }

        if (! $this->option('yes') && ! $this->confirm('Видалити?', false)) {
            $this->line('Нічого не видалено.');

            return self::FAILURE;
        }

        foreach ($plan->databases as $name) {
            $catalog->drop($name);
        }
        $this->line('Видалено: '.count($plan->databases).'.');

        return self::SUCCESS;
    }
}
