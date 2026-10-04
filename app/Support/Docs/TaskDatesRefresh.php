<?php

namespace App\Support\Docs;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * docs/tasks/M-14-refresh-button.md: runs `tools/task-dates.sh` from inside the
 * container and writes the result next to the application, not into the
 * repository.
 *
 * The screen used to say, honestly and helplessly, that its commits were stale.
 * `M-10` made the dates file follow the board, but the board is regenerated when
 * a card's status changes, and code commits arrive between those moments.
 *
 * Two things stay as they were, on purpose. `docs:tasks:check` still demands
 * `--dates` explicitly (ADR 0030): a check needs freshness it can prove, a
 * screen needs presence, and feeding the check from here would bring back the
 * fault `M-07` cured. And `docs/tasks/DATES.tsv` stays committed and untouched,
 * so a fresh machine has the file before anyone presses anything.
 *
 * The script only ever reads history — `git log`, `git show`, `git rev-parse`.
 * Nothing here writes to the repository, and nothing may: no commit, no push,
 * no fetch, no checkout.
 */
final class TaskDatesRefresh
{
    public const TIMEOUT_SECONDS = 120;

    private function __construct(
        public readonly bool $ok,
        /** Human-readable Ukrainian sentence: what happened, or why it could not. */
        public readonly string $message,
    ) {}

    /**
     * @param  string|null  $gitBinary  What to probe for git. The test passes a name that
     *                                  does not exist, which is the honest way to reach the
     *                                  "no git" branch: emptying PATH does not hide a binary
     *                                  from `proc_open`, it only makes the script fail later
     *                                  with a message about `dirname`.
     */
    public static function run(?string $script = null, ?string $target = null, ?string $root = null, ?string $gitBinary = null): self
    {
        $script ??= (string) config('development.dates_script');
        $target ??= (string) config('development.dates_file_fresh');
        $root ??= base_path();

        if (! is_file($script)) {
            return new self(false, "Скрипт {$script} не знайдено, оновити нема чим.");
        }

        if (self::git($root, $gitBinary) === null) {
            return new self(false, 'У контейнері немає git, тож зібрати дані про коміти звідси неможливо. Зберіть файл на хості: tools/task-dates.sh > docs/tasks/DATES.tsv');
        }

        $process = new Process(['bash', $script], $root, null, null, self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return new self(false, 'Збирання тривало довше за '.self::TIMEOUT_SECONDS.' с і було припинене. Файл не змінено.');
        }

        if (! $process->isSuccessful()) {
            return new self(false, 'Скрипт завершився з помилкою: '.self::firstLine($process->getErrorOutput() ?: $process->getOutput()));
        }

        $output = $process->getOutput();

        // A run that produced no rows means something is wrong with the repository, not
        // that there are no cards; overwriting a good file with it would lose the screen.
        if (! str_contains($output, "\n") || trim($output) === '') {
            return new self(false, 'Скрипт нічого не повернув, файл не змінено.');
        }

        $dir = dirname($target);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return new self(false, "Каталог {$dir} не створюється, нема куди писати.");
        }

        if (@file_put_contents($target, $output) === false) {
            return new self(false, "Файл {$target} не записується.");
        }

        return new self(true, 'Дані про коміти оновлено.');
    }

    /** The git binary, or null when the container has none — the state before M-14. */
    public static function git(?string $root = null, ?string $binary = null): ?string
    {
        $process = new Process([$binary ?? 'git', '--version'], $root ?? base_path(), null, null, 10);

        try {
            $process->run();
        } catch (\Throwable) {
            return null;
        }

        return $process->isSuccessful() ? trim($process->getOutput()) : null;
    }

    private static function firstLine(string $text): string
    {
        $line = strtok(trim($text), "\n");

        return $line === false || $line === '' ? 'без пояснення' : $line;
    }
}
