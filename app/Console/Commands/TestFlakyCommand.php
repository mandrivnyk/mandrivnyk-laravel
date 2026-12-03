<?php

namespace App\Console\Commands;

use App\Support\Docs\DailyReport;
use App\Support\Testing\FlakyRuns;
use Illuminate\Console\Command;

/**
 * P-511: which tests fell in FULL runs, and how often each.
 *
 * This is the answer P-457 was waiting for. That card found and fixed ONE floating test and had
 * ten green runs in a row to show for it - both true. But 139 full runs later 19 were red, more
 * often than before, so what was fixed was a test and not the phenomenon. The reason nobody could
 * go further: the journal said how many fell and never which.
 *
 * The journal lives outside the container, so this reads the same export as `docs:day`
 * ({@see DailyReport::RUNS}). Missing export and «no names yet» are DIFFERENT
 * answers and are printed as such: the first means the instrument cannot see, the second that the
 * instrument sees and the red runs predate the names.
 *
 * Named `tests:flaky`, NOT `test:flaky`, and the difference is not cosmetic (03.12). A command under
 * the `test:` namespace turns `artisan test` itself into a namespace router, and since Symfony Console
 * 8.2 (which came with laravel/framework 13.45) such a router reads the first positional argument as a
 * sub-command name and REFUSES any option it does not declare itself. With `test:flaky` present,
 * `artisan test --parallel --processes=4 tests/Unit` died on «The "--processes" option does not exist»
 * and «There is no command "tests/Unit" under "test"» - that is, the whole parallel suite, including
 * `tools/test-parallel.sh` and `tools/verify.sh`. One letter in this signature is what keeps
 * `artisan test` an ordinary command. Do not move it back.
 */
class TestFlakyCommand extends Command
{
    protected $signature = 'tests:flaky
        {--log= : the exported run journal; storage/app/test-runs.tsv by default}
        {--full-from= : how many tests make a run full; 4000 by default}
        {--since= : only rows from this day on, Y-m-d}';

    protected $description = 'Які тести падали в повних прогонах і скільки разів кожен';

    public function handle(): int
    {
        $path = $this->option('log') ?: base_path(DailyReport::RUNS);
        $full = (int) ($this->option('full-from') ?: FlakyRuns::FULL_FROM);
        $answer = FlakyRuns::of($path, $full, $this->option('since') ?: null);

        if ($answer['state'] === 'unknown') {
            $this->warn('Журнал прогонів не читається: '.$path);
            $this->line('Він живе поза контейнером ('.'~/.local/state/mandrivnyk/test-runs.log'.'); експортуйте його туди.');

            return self::FAILURE;
        }

        $share = $answer['full'] > 0 ? round($answer['red'] / $answer['full'] * 100, 1) : 0.0;
        $this->line('Журнал:      '.$path);
        $this->line('Рядків:      '.$answer['rows']);
        $this->line('Повних:      '.$answer['full'].' (від '.$full.' тестів)');
        $this->line('З них червоних: '.$answer['red'].' ('.$share.' %)');
        $this->line('  із назвами:   '.$answer['named']);
        $this->line('  без назв:     '.$answer['unnamed'].' — рядки давніші за P-511, назв для них не існує');
        $this->newLine();

        if ($answer['tests'] === []) {
            $this->line($answer['named'] === 0
                ? 'Жоден червоний повний прогін ще не лишив назв. Перший такий прогін їх лишить.'
                : 'Червоні прогони з назвами є, але назв у їхньому одинадцятому полі немає.');

            return self::SUCCESS;
        }

        $this->table(
            ['тест', 'падінь', 'дні'],
            array_map(
                fn (string $name, array $row) => [$name, $row['count'], implode(', ', $row['days'])],
                array_keys($answer['tests']),
                $answer['tests']
            )
        );
        $this->line('Різних тестів: '.count($answer['tests']));

        return self::SUCCESS;
    }
}
