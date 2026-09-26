<?php

namespace App\Modules\Rental\Deletion;

use Illuminate\Support\Collection;

/**
 * docs/tasks/P-24-delete-guards.md: the outcome of inspecting a record
 * before deletion. `$blockers` are RESTRICT-backed relations — any of them
 * above zero means the database would refuse the delete with a 500, so the
 * card asks for a sentence instead. `$warnings` are relations that would go
 * through silently (CASCADE, SET NULL) and are named only so the manager
 * sees them before confirming, never a reason to refuse.
 *
 * Same shape for all three entities (product, category, location) on
 * purpose — `DeletionGuard` is the one place that knows *which* relations
 * apply to which model; this class only knows how to turn a list of counted
 * reasons into a sentence.
 */
final class DeletionCheck
{
    /**
     * @param  list<DeletionReason>  $blockers
     * @param  list<DeletionReason>  $warnings
     */
    public function __construct(
        public readonly array $blockers = [],
        public readonly array $warnings = [],
    ) {}

    public function isBlocked(): bool
    {
        foreach ($this->blockers as $reason) {
            if ($reason->count > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * All blockers named with their count, even the ones that are zero —
     * the card asks the message to name "що саме і скільки", as a full
     * checklist, not just the relation that happens to be the culprit.
     */
    public function blockersSentence(): string
    {
        return self::sentence($this->blockers);
    }

    /**
     * `null` when there is nothing to warn about — callers show nothing in
     * that case rather than a sentence about an empty consequence.
     *
     * Zero-count warnings are dropped, unlike `blockersSentence()`, which
     * names every blocker including the zeros. The asymmetry is the point:
     * a blocked delete has already happened, so the full checklist explains
     * it, while a warning with nothing behind it explains nothing. Measured
     * on dev 2026-09-26: of the 28 categories nothing blocks, 18 have
     * neither pivot rows nor children, and they used to be told deletion
     * "не безслідно" followed by two zeros — a warning that cries wolf on
     * an empty field teaches people to skip the one that matters (the
     * largest of them would cut 34 product links loose).
     */
    public function warningsSentence(): ?string
    {
        $warnings = array_values(array_filter(
            $this->warnings,
            fn (DeletionReason $reason): bool => $reason->count > 0,
        ));

        if ($warnings === []) {
            return null;
        }

        return self::sentence($warnings);
    }

    /**
     * Looks a warning up by its stable key — used by
     * `DeletionGuard::categoryBulkWarnings()` to total one specific warning
     * (e.g. "pivot_links") across a selection, without the caller having to
     * know the Ukrainian label it is displayed under.
     */
    public function warning(string $key): int
    {
        foreach ($this->warnings as $reason) {
            if ($reason->key === $key) {
                return $reason->count;
            }
        }

        return 0;
    }

    /**
     * @param  list<DeletionReason>  $reasons
     */
    private static function sentence(array $reasons): string
    {
        return Collection::make($reasons)
            ->map(fn (DeletionReason $reason): string => "{$reason->label}: {$reason->count}")
            ->implode('. ').'.';
    }
}
