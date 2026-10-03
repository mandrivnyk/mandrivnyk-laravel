<?php

namespace App\Support\Docs;

/**
 * P-82 / ADR 0030: where the project stands, for the Розробка screen. Three sections,
 * and none of them folds into one number:
 *
 *  - waiting: what needs a human (review; todo blocked by an open dependency, with the
 *    blockers named; todo whose dependencies are all done);
 *  - modules: the declared list from docs/tasks/MILESTONES.md. The state is the owner's
 *    judgement and is only read here, never derived from cards. Card counts are shown
 *    "із написаного": done among the cards that exist, which is not a share of the work
 *    needed. A module with no cards is shown as such, not as complete;
 *  - returns: the report's rule (TaskReport, section 2: kind доведення/дефект, not
 *    скасовано) restricted to cards that name another card in Залежності, grouped by the
 *    Віха of the returning card.
 *
 * It reads {@see TaskCatalogue} (itself on top of TaskCorpus) and one extra file. It has
 * no total and no percent on purpose: the denominator of "the project" is unknown.
 */
final class ProjectStanding
{
    private const CANCELLED = 'скасовано';

    private const RETURN_KINDS = ['доведення', 'дефект'];

    /**
     * @param  list<array<string, mixed>>  $waitingReview
     * @param  list<array<string, mixed>>  $blocked
     * @param  list<array<string, mixed>>  $ready
     * @param  list<array<string, mixed>>  $modules
     * @param  list<array<string, mixed>>  $unplaced
     * @param  list<array<string, mixed>>  $returns
     */
    public function __construct(
        public readonly array $waitingReview,
        public readonly array $blocked,
        public readonly array $ready,
        public readonly array $modules,
        public readonly array $unplaced,
        public readonly array $returns,
        public readonly ?string $modulesProblem,
    ) {}

    public static function build(TaskCatalogue $catalogue, ?string $milestonesFile): self
    {
        $cards = $catalogue->cards;
        $byId = [];
        foreach ($cards as $c) {
            $byId[$c['id']] = $c;
        }

        $review = [];
        $blocked = [];
        $ready = [];
        foreach ($cards as $c) {
            if ($c['status'] === 'review') {
                $review[] = $c;
            } elseif ($c['status'] === 'todo') {
                $open = array_values(array_filter($c['dependsOn'], fn (array $d) => $d['status'] !== 'done'));
                if ($open === []) {
                    $ready[] = $c;
                } else {
                    $blocked[] = $c + ['openDependencies' => $open];
                }
            }
        }

        [$declared, $problem] = self::readModules($milestonesFile);
        $modules = self::modules($declared, $cards);
        $known = [];
        foreach ($declared as $m) {
            if ($m['milestone'] !== null) {
                $known[$m['milestone']] = true;
            }
        }

        $unplaced = [];
        if ($problem === null) {
            foreach ($cards as $c) {
                if (! isset($known[$c['milestone']])) {
                    $unplaced[$c['milestone']][] = $c['id'];
                }
            }
            $unplaced = array_map(fn (string $m, array $ids) => ['milestone' => $m, 'ids' => $ids], array_keys($unplaced), $unplaced);
        }

        return new self($review, $blocked, $ready, $modules, $unplaced, self::returns($cards, $declared), $problem);
    }

    /** The report's numerator, one card at a time. */
    public static function isReturn(array $card): bool
    {
        return in_array($card['kind'], self::RETURN_KINDS, true) && $card['status'] !== self::CANCELLED;
    }

    /**
     * @return array{0: list<array{number: string, name: string, state: string, milestone: ?string}>, 1: ?string}
     */
    private static function readModules(?string $file): array
    {
        if ($file === null || ! is_file($file)) {
            return [[], 'файлу docs/tasks/MILESTONES.md немає: перелік модулів і їхній стан екрану нізвідки взяти. Це не означає, що модулів нуль.'];
        }

        $rows = [];
        foreach (preg_split('/\r\n|\n/', (string) file_get_contents($file)) as $line) {
            if (! str_starts_with(ltrim($line), '|')) {
                continue;
            }
            $cells = array_map(fn (string $x) => trim(str_replace(['*', '`'], '', $x)), explode('|', trim(trim($line), '|')));
            if (count($cells) !== 4 || ! ctype_digit($cells[0])) {
                continue;
            }
            $milestone = mb_strtolower($cells[3]) === 'немає віхи' || $cells[3] === '' ? null : $cells[3];
            $rows[] = ['number' => $cells[0], 'name' => $cells[1], 'state' => $cells[2], 'milestone' => $milestone];
        }

        return $rows === []
            ? [[], 'у docs/tasks/MILESTONES.md не знайдено жодного рядка таблиці модулів (колонки: №, модуль, стан, віха).']
            : [$rows, null];
    }

    /**
     * @param  list<array{number: string, name: string, state: string, milestone: ?string}>  $declared
     * @param  list<array<string, mixed>>  $cards
     * @return list<array<string, mixed>>
     */
    private static function modules(array $declared, array $cards): array
    {
        $out = [];
        foreach ($declared as $m) {
            $row = $m + ['cards' => null, 'done' => null, 'cancelled' => null, 'sharedWith' => []];
            if ($m['milestone'] !== null) {
                $in = array_values(array_filter($cards, fn (array $c) => $c['milestone'] === $m['milestone']));
                $cancelled = count(array_filter($in, fn (array $c) => $c['status'] === self::CANCELLED));
                $row['cards'] = count($in) - $cancelled;
                $row['cancelled'] = $cancelled;
                $row['done'] = count(array_filter($in, fn (array $c) => $c['status'] === 'done'));
                foreach ($declared as $other) {
                    if ($other['number'] !== $m['number'] && $other['milestone'] === $m['milestone']) {
                        $row['sharedWith'][] = $other['name'];
                    }
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * One row per milestone, in the order of the declared list; modules that share a
     * milestone share the row, because a card has a milestone and not a module.
     *
     * @param  list<array<string, mixed>>  $cards
     * @param  list<array{number: string, name: string, state: string, milestone: ?string}>  $declared
     * @return list<array<string, mixed>>
     */
    private static function returns(array $cards, array $declared): array
    {
        $names = [];
        $order = [];
        foreach ($declared as $m) {
            if ($m['milestone'] !== null) {
                $names[$m['milestone']][] = $m['name'];
                $order[$m['milestone']] = true;
            }
        }
        foreach ($cards as $c) {
            $order[$c['milestone']] ??= true;
        }

        $rows = [];
        foreach (array_keys($order) as $milestone) {
            $returning = array_values(array_filter($cards, fn (array $c) => $c['milestone'] === $milestone && self::isReturn($c) && $c['dependsOn'] !== []));
            $base = count(array_filter($cards, fn (array $c) => $c['milestone'] === $milestone && $c['kind'] !== 'процес' && $c['status'] !== self::CANCELLED));
            if ($returning === [] && ! isset($names[$milestone])) {
                continue;
            }
            $rows[] = [
                'milestone' => $milestone,
                'modules' => $names[$milestone] ?? [],
                'count' => count($returning),
                'of' => $base,
                'cards' => $returning,
            ];
        }

        return $rows;
    }
}
