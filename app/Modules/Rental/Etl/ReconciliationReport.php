<?php

namespace App\Modules\Rental\Etl;

/**
 * Printable result of `rental:catalogue:verify` — docs/tasks/E-01, "Звірка —
 * обовʼязкова частина задачі". `ok` drives the command's exit code;
 * `lines` is printed as-is, in order, mismatches included rather than hidden.
 */
class ReconciliationReport
{
    public bool $ok = true;

    /** @var string[] */
    public array $lines = [];

    public function info(string $line): void
    {
        $this->lines[] = $line;
    }

    /**
     * Records a COUNT-or-SUM check. Anything that fails flips the whole
     * report to failing — CLAUDE.md: "Задача не виконана без звірки, яка
     * збіглася."
     */
    public function check(string $label, int|string $legacy, int|string $app): void
    {
        $matches = (string) $legacy === (string) $app;
        $this->ok = $this->ok && $matches;
        $mark = $matches ? 'OK' : 'MISMATCH';
        $this->lines[] = sprintf('[%s] %s: legacy=%s app=%s', $mark, $label, $legacy, $app);
    }

    public function fail(string $label): void
    {
        $this->ok = false;
        $this->lines[] = sprintf('[MISMATCH] %s', $label);
    }
}
