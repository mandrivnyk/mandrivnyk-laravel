<?php

namespace App\Support\Docs;

use DateTimeImmutable;

/**
 * docs/tasks/M-14-refresh-button.md: which of the two dates files the screen
 * reads, and which one it should say it is reading.
 *
 * There are two because they answer to different owners. `docs/tasks/DATES.tsv`
 * is committed, so a fresh checkout has commits and dates before anyone has
 * pressed anything. `storage/app/task-dates.tsv` is what the button writes, so
 * pressing it does not leave the working tree dirty for someone else to commit.
 *
 * The newer one wins, judged by the `# built` stamp the script puts in the file
 * rather than by the file's mtime: a checkout rewrites mtime and would make a
 * year-old committed file look newer than a fresh one. A file with no stamp
 * falls back to its mtime, and a file that does not exist never wins.
 */
final class TaskDatesChoice
{
    private function __construct(
        /** Absolute path of the file to read, or null when neither exists. */
        public readonly ?string $path,
        /** How to name it on the screen, e.g. `docs/tasks/DATES.tsv`. */
        public readonly string $label,
        /** True when the chosen file is the one the button writes. */
        public readonly bool $fresh,
    ) {}

    public static function newer(?string $committed, ?string $fresh, ?string $root = null): self
    {
        $root ??= base_path();

        $committedAt = self::stampOf($committed);
        $freshAt = self::stampOf($fresh);

        if ($freshAt !== null && ($committedAt === null || $freshAt >= $committedAt)) {
            return new self($fresh, self::label($fresh, $root), true);
        }

        if ($committedAt !== null) {
            return new self($committed, self::label($committed, $root), false);
        }

        return new self(null, self::label($committed, $root), false);
    }

    private static function stampOf(?string $path): ?DateTimeImmutable
    {
        if ($path === null || ! is_file($path)) {
            return null;
        }

        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return null;
        }

        $first = fgets($handle);
        fclose($handle);

        if (is_string($first) && preg_match('/^#\s*built\s+(\S+)/', $first, $m)) {
            $time = DateTimeImmutable::createFromFormat(DATE_ATOM, $m[1]);
            if ($time !== false) {
                return $time;
            }
        }

        $mtime = @filemtime($path);

        return $mtime === false ? null : (new DateTimeImmutable)->setTimestamp($mtime);
    }

    private static function label(?string $path, string $root): string
    {
        if ($path === null) {
            return 'docs/tasks/DATES.tsv';
        }

        return str_starts_with($path, $root.DIRECTORY_SEPARATOR)
            ? substr($path, strlen($root) + 1)
            : $path;
    }
}
