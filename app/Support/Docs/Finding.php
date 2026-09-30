<?php

namespace App\Support\Docs;

/**
 * docs/tasks/M-01-tasks-check-command.md: one message of `docs:tasks:check`.
 * Every finding names `path:line`; a finding without a place is not accepted.
 */
final class Finding
{
    public const BLOCK = 'block';

    public const WARN = 'warn';

    public function __construct(
        public readonly string $rule,
        public readonly string $severity,
        public readonly string $path,
        public readonly int $line,
        public readonly string $message,
    ) {}

    public function location(): string
    {
        return $this->path.':'.max(1, $this->line);
    }
}
