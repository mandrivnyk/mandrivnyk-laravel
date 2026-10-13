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
     * @param  list<array{step: string, state: string, contents: string, closes: string, here: bool}>  $roadmap
     * @param  list<array{type: string, text?: string, rows?: list<list<string>>}>  $whereWeAre
     */
    public function __construct(
        public readonly array $waitingReview,
        public readonly array $blocked,
        public readonly array $ready,
        public readonly array $modules,
        public readonly array $unplaced,
        public readonly array $returns,
        public readonly ?string $modulesProblem,
        public readonly array $roadmap = [],
        public readonly ?string $roadmapProblem = null,
        public readonly array $whereWeAre = [],
        public readonly ?string $whereWeAreProblem = null,
        /**
         * P-263: `waitingReview` cut by the presence of a browser-check section and by its closing
         * line. The four lists hold the same cards as `waitingReview`, each card in exactly one.
         *
         * @var array{nothing: list<array<string, mixed>>, remains: list<array<string, mixed>>, unsummarised: list<array<string, mixed>>, unchecked: list<array<string, mixed>>}
         */
        public readonly array $reviewSplit = ['nothing' => [], 'remains' => [], 'unsummarised' => [], 'unchecked' => []],
    ) {}

    public static function build(TaskCatalogue $catalogue, ?string $milestonesFile): self
    {
        $cards = $catalogue->cards;
        $byId = [];
        foreach ($cards as $c) {
            $byId[$c['id']] = $c;
        }

        $review = [];
        $split = ['nothing' => [], 'remains' => [], 'unsummarised' => [], 'unchecked' => []];
        $blocked = [];
        $ready = [];
        foreach ($cards as $c) {
            if ($c['status'] === 'review') {
                $review[] = $c;
                $kind = $c['browser']['summary']['kind'] ?? null;
                $split[$c['browser'] === null ? 'unchecked' : match ($kind) {
                    BrowserCheck::NOTHING => 'nothing',
                    BrowserCheck::REMAINS => 'remains',
                    default => 'unsummarised',
                }][] = $c;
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

        [$roadmap, $roadmapProblem] = self::readRoadmap($milestonesFile);

        [$where, $whereProblem] = self::readWhereWeAre($milestonesFile);

        return new self($review, $blocked, $ready, $modules, $unplaced, self::returns($cards, $declared), $problem, $roadmap, $roadmapProblem, $where, $whereProblem, $split);
    }

    /** The report's numerator, one card at a time. */
    public static function isReturn(array $card): bool
    {
        return in_array($card['kind'], self::RETURN_KINDS, true) && $card['status'] !== self::CANCELLED;
    }

    /**
     * P-215: the file is cut into sections by its headings, and each table is read only from
     * the section that holds its own header row. Before this a row of four cells with a
     * digit first was taken as a module wherever in the file it stood; the roadmap table
     * escaped only because it has five columns, which was luck and not a guard.
     *
     * @return list<array{heading: string, level: int, lines: list<string>}>
     */
    private static function sections(string $file): array
    {
        $sections = [['heading' => '', 'level' => 0, 'lines' => []]];
        foreach (preg_split('/\r\n|\n/', (string) file_get_contents($file)) as $line) {
            if (preg_match('/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/u', $line, $m)) {
                $sections[] = ['heading' => trim(str_replace(['*', '`'], '', $m[2])), 'level' => strlen($m[1]), 'lines' => []];
            } else {
                $sections[count($sections) - 1]['lines'][] = $line;
            }
        }

        return $sections;
    }

    /**
     * @param  bool  $keepBold  P-236: only "Де ми насправді" asks for it; the marks of bold are then kept
     *                          for {@see self::emphasis()}. The modules table and the roadmap never do,
     *                          because their row detection reads the cleaned cells.
     * @return list<string>|null the cells of a table line, cleaned of bold and code marks; null for any other line
     */
    private static function cells(string $line, bool $keepBold = false): ?array
    {
        if (! str_starts_with(ltrim($line), '|')) {
            return null;
        }

        return array_map(fn (string $x) => trim(str_replace($keepBold ? ['`'] : ['*', '`'], '', $x)), explode('|', trim(trim($line), '|')));
    }

    /**
     * P-236: text of "Де ми насправді" for the page. Escaped first, and only then is
     * **x** turned into <strong>x</strong>, so nothing from the file can become any other markup.
     * Stars left over (single, unpaired) go, as they went before.
     */
    public static function emphasis(string $text): string
    {
        $html = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', e($text));

        return str_replace('*', '', $html);
    }

    /**
     * The body rows of the table in one section whose header row is exactly $header (compared
     * lowercased), as lists of cells. The separator row is dropped; rows are those of the
     * table itself, which ends at the first line that is not a table line.
     *
     * @param  list<string>  $header
     * @return list<list<string>>|null null when the section holds no such table
     */
    private static function tableRows(array $section, array $header): ?array
    {
        $rows = null;
        foreach ($section['lines'] as $line) {
            $cells = self::cells($line);
            if ($rows === null) {
                if ($cells !== null && array_map('mb_strtolower', $cells) === $header) {
                    $rows = [];
                }

                continue;
            }
            if ($cells === null) {
                break;
            }
            if (count($cells) === count($header) && ! preg_match('/^:?-{3,}:?$/', $cells[0])) {
                $rows[] = $cells;
            }
        }

        return $rows;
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
        foreach (self::sections($file) as $section) {
            foreach (self::tableRows($section, ['#', 'модуль', 'стан', 'віха']) ?? [] as $cells) {
                if (! ctype_digit($cells[0])) {
                    continue;
                }
                $milestone = mb_strtolower($cells[3]) === 'немає віхи' || $cells[3] === '' ? null : $cells[3];
                $rows[] = ['number' => $cells[0], 'name' => $cells[1], 'state' => $cells[2], 'milestone' => $milestone];
            }
        }

        return $rows === []
            ? [[], 'у docs/tasks/MILESTONES.md не знайдено жодного рядка таблиці модулів (колонки: №, модуль, стан, віха).']
            : [$rows, null];
    }

    /**
     * P-215: the steps of the roadmap, in the order of the file. Everything is read: the state
     * of a step is the owner's word in the file, and it is derived from no card (ADR 0030).
     * The marker "ми тут" is whatever stands in the last column; how many steps carry it is
     * reported, not corrected.
     *
     * @return array{0: list<array{step: string, state: string, contents: string, closes: string, here: bool}>, 1: ?string}
     */
    private static function readRoadmap(?string $file): array
    {
        if ($file === null || ! is_file($file)) {
            return [[], 'файлу docs/tasks/MILESTONES.md немає: дорожню карту екрану нізвідки взяти. Це не означає, що кроків нуль.'];
        }

        $rows = [];
        $found = false;
        foreach (self::sections($file) as $section) {
            if (mb_strtolower($section['heading']) !== 'дорожня карта') {
                continue;
            }
            $found = true;
            foreach (self::tableRows($section, ['крок', 'стан', 'що в ньому', 'коли закривається', 'де ми']) ?? [] as $c) {
                $rows[] = ['step' => $c[0], 'state' => $c[1], 'contents' => $c[2], 'closes' => $c[3], 'here' => $c[4] !== ''];
            }
        }

        if (! $found) {
            return [[], 'у docs/tasks/MILESTONES.md немає розділу «Дорожня карта»: кроків екрану нізвідки взяти. Це не означає, що кроків нуль.'];
        }
        if ($rows === []) {
            return [[], 'у розділі «Дорожня карта» файлу docs/tasks/MILESTONES.md не знайдено таблиці кроків (колонки: крок, стан, що в ньому, коли закривається, де ми).'];
        }
        $here = count(array_filter($rows, fn (array $r) => $r['here']));
        $note = $here === 1 ? null : ($here === 0
            ? 'У дорожній карті жоден крок не позначено «ми тут»: екран не вгадує, де ми.'
            : 'У дорожній карті «ми тут» позначено на кількох кроках одразу: так бути не повинно, виправте файл.');

        return [$rows, $note === null ? null : $note];
    }

    /**
     * P-233: the subsection "Де ми насправді" of the roadmap, read from the file like the table
     * above it and from nowhere else. It is the subsection that sits inside the roadmap section
     * (deeper heading, before the next heading of the roadmap's own level or higher); the
     * roadmap table itself is still read only from the roadmap's own lines, which end at the
     * first heading, so the subsection never reaches the steps. Blocks come out in file order:
     * a paragraph (its lines joined) or a table (header row first), cleaned of bold and code marks.
     *
     * @return array{0: list<array{type: string, text?: string, rows?: list<list<string>>}>, 1: ?string}
     */
    private static function readWhereWeAre(?string $file): array
    {
        if ($file === null || ! is_file($file)) {
            return [[], 'файлу docs/tasks/MILESTONES.md немає: розділу «Де ми насправді» екрану нізвідки взяти.'];
        }

        $sections = self::sections($file);
        $roadmap = null;
        foreach ($sections as $i => $section) {
            if (mb_strtolower($section['heading']) === 'дорожня карта') {
                $roadmap = $i;
                break;
            }
        }
        if ($roadmap === null) {
            return [[], 'у docs/tasks/MILESTONES.md немає розділу «Дорожня карта», а отже й розділу «Де ми насправді» в ньому.'];
        }

        $lines = null;
        for ($i = $roadmap + 1; $i < count($sections) && $sections[$i]['level'] > $sections[$roadmap]['level']; $i++) {
            if (mb_strtolower($sections[$i]['heading']) === 'де ми насправді') {
                $lines = $sections[$i]['lines'];
                break;
            }
        }
        if ($lines === null) {
            return [[], 'у розділі «Дорожня карта» файлу docs/tasks/MILESTONES.md немає підрозділу «Де ми насправді».'];
        }

        $blocks = [];
        $paragraph = [];
        $table = [];
        $flush = function () use (&$blocks, &$paragraph, &$table): void {
            if ($paragraph !== []) {
                $blocks[] = ['type' => 'p', 'text' => trim(str_replace('`', '', implode(' ', $paragraph)))];
            }
            if ($table !== []) {
                $blocks[] = ['type' => 'table', 'rows' => $table];
            }
            $paragraph = $table = [];
        };
        foreach ($lines as $line) {
            $cells = self::cells($line, true);
            if ($cells !== null) {
                if ($paragraph !== []) {
                    $flush();
                }
                if (! preg_match('/^:?-{3,}:?$/', $cells[0])) {
                    $table[] = $cells;
                }
            } elseif (trim($line) === '') {
                $flush();
            } else {
                if ($table !== []) {
                    $flush();
                }
                $paragraph[] = trim($line);
            }
        }
        $flush();

        return $blocks === []
            ? [[], 'підрозділ «Де ми насправді» у docs/tasks/MILESTONES.md порожній.']
            : [$blocks, null];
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
