<?php

namespace App\Support\Docs;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * docs/tasks/P-373: how many commits of `main` exist only on this machine, read as
 * `git rev-list --count origin/main..main` and shown on the Розробка screen.
 *
 * Three states, and the third must never pass for the first: zero means "the copy is
 * fresh", a number means "that many commits exist in one place", and "unknown" means git,
 * the repository, `main` or `origin/main` could not be read. A missing answer is not zero.
 * It reads the local tracking ref `origin/main` (what the last push or fetch left); it
 * never fetches and never pushes.
 */
final class UnpushedCommits
{
    public const FRESH = 'fresh';

    public const BEHIND = 'behind';

    public const UNKNOWN = 'unknown';

    private function __construct(
        public readonly string $state,
        public readonly ?int $count,
    ) {}

    /**
     * @param  string|null  $gitBinary  Tests pass a name that does not exist to reach "no git".
     */
    public static function measure(?string $root = null, ?string $gitBinary = null, string $local = 'main', string $remote = 'origin/main'): self
    {
        $root ??= base_path();

        try {
            $process = new Process([$gitBinary ?? 'git', '-C', $root, 'rev-list', '--count', $remote.'..'.$local], null, null, null, 10);
            $process->run();
        } catch (Throwable) {
            return new self(self::UNKNOWN, null);
        }

        $out = trim($process->getOutput());
        if (! $process->isSuccessful() || ! ctype_digit($out)) {
            return new self(self::UNKNOWN, null);
        }

        $n = (int) $out;

        return new self($n === 0 ? self::FRESH : self::BEHIND, $n);
    }

    /** The sentence the screen shows; it carries the verdict in words, not only in colour. */
    public function sentence(): string
    {
        return match ($this->state) {
            self::FRESH => 'Копія в GitHub свіжа: невідправлених комітів 0.',
            self::BEHIND => "Невідправлених комітів: {$this->count}. Стільки комітів існує в одному екземплярі, на цьому сервері. Потрібна дія: відправити main.",
            default => 'Невідомо, скільки комітів не відправлено: git, main або origin/main недоступні. Це не нуль.',
        };
    }
}
