<?php

namespace App\Modules\Rental\Deletion;

use Illuminate\Support\Collection;

/**
 * docs/tasks/P-24-delete-guards.md and docs/tasks/P-09-catalogue-bulk-actions.md's
 * standing rule for mass actions: a report names how many were deleted and
 * how many were skipped, and *why* — "прибрано 0, пропущено 0" is not a
 * report. `$skippedByReason` counts skipped **records**, one per blocking
 * reason that applied to them (a record blocked by two reasons at once is
 * counted under both — the sum of this map is not required to equal
 * `$skipped`).
 */
final class BulkDeletionResult
{
    /**
     * @param  array<string, array{label: string, count: int}>  $skippedByReason
     */
    public function __construct(
        public readonly int $deleted,
        public readonly int $skipped,
        public readonly array $skippedByReason = [],
    ) {}

    public function sentence(): string
    {
        $sentence = __('Видалено: :deleted. Пропущено: :skipped.', ['deleted' => $this->deleted, 'skipped' => $this->skipped]);

        if ($this->skippedByReason === []) {
            return $sentence;
        }

        $reasons = Collection::make($this->skippedByReason)
            ->map(fn (array $reason): string => "{$reason['label']} — {$reason['count']}")
            ->implode(', ');

        return $sentence.' '.__('Причина: :reasons.', ['reasons' => $reasons]);
    }
}
