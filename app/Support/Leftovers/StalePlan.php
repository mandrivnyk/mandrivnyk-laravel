<?php

namespace App\Support\Leftovers;

/**
 * P-253: what `runs:leftovers --stale` may remove. The only place that decides.
 *
 * A prefix is taken only when ALL of these hold; each has a test that fails when it is removed:
 *  - it is not the shared build database (`mandrivnyk_app_test` and its `_test_<N>`): LeftoverReport::group
 *    keeps those apart, and every prefix is then resolved through DropPlan, which refuses them again;
 *  - its newest change is at least `$hours` old (the age is the whole point: never "everything that looks like");
 *  - a database with no tables has no age, so a prefix whose age is unknown is NOT taken (it may be a run
 *    that has just created its databases and not migrated yet);
 *  - no running test is standing on it (`$live`); when a running test's prefix cannot be read (`$live === null`)
 *    nothing may be applied at all;
 *  - it is not the prefix this process is connected to (DropPlan).
 *
 * Pure: names, timestamps and the list of live prefixes in; a plan out. No I/O.
 */
final class StalePlan
{
    public const DEFAULT_HOURS = 24;

    /**
     * @param  list<array{prefix: string, databases: list<string>, changed: string, hours: int}>  $take
     * @param  array<string, string>  $skipped  prefix => why it stays
     */
    private function __construct(
        public readonly array $take,
        public readonly array $skipped,
        public readonly bool $liveUnknown,
    ) {}

    /**
     * @param  array<string, ?string>  $existing  name => last change (server clock)
     * @param  list<string>|null  $live  prefixes with a running test; null when one could not be read
     */
    public static function for(array $existing, string $now, int $hours, string $current, ?array $live): self
    {
        $take = [];
        $skipped = [];
        $liveSet = array_flip($live ?? []);

        foreach (LeftoverReport::group($existing)['prefixes'] as $prefix => $info) {
            if (isset($liveSet[$prefix])) {
                $skipped[$prefix] = 'під ним іде прогін';

                continue;
            }
            if ($info['changed'] === null) {
                $skipped[$prefix] = 'вік невідомий (у базах немає таблиць)';

                continue;
            }
            $age = (int) floor((strtotime($now) - strtotime($info['changed'])) / 3600);
            if ($age < $hours) {
                $skipped[$prefix] = "молодший за {$hours} год (вік {$age} год)";

                continue;
            }

            $plan = DropPlan::for((string) $prefix, $existing, $current);
            if ($plan->refusal !== null) {
                $skipped[$prefix] = $plan->refusal;

                continue;
            }

            $take[] = ['prefix' => (string) $prefix, 'databases' => $plan->databases, 'changed' => $info['changed'], 'hours' => $age];
        }

        return new self($take, $skipped, $live === null);
    }

    public function databaseCount(): int
    {
        return array_sum(array_map(fn ($t) => count($t['databases']), $this->take));
    }
}
