<?php

namespace App\Modules\Rental\Deletion;

/**
 * docs/tasks/P-24-delete-guards.md: one thing that either holds a record
 * back from deletion (a `blocker`) or will happen quietly if deletion goes
 * ahead (a `warning`) — `$key` is the stable identifier a caller can look
 * up by (`DeletionCheck::warning()`), `$label` is the Ukrainian phrase shown
 * to the manager, `$count` is the number that makes it concrete rather than
 * a vague "some records".
 */
final class DeletionReason
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly int $count,
    ) {}
}
