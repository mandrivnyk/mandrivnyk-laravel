<?php

namespace App\Support\Docs;

/**
 * P-81 / ADR 0030: what the Розробка screen shows, built from the cards on every
 * call. There is no second parser here: fields come from {@see TaskCorpus} and
 * {@see TaskCard}, so a card the check reads one way is read the same way on screen.
 * Nothing is cached and nothing is written.
 *
 * Age (`created`, `closed`: git, verifiable) and the executor's own claim (`work`:
 * agents, duration) stay in separate keys (ADR 0030, item 4). A missing value is
 * null or an empty list, never a zero.
 */
final class TaskCatalogue
{
    /**
     * @param  list<array<string, mixed>>  $cards  sorted by ID
     * @param  list<string>  $milestones  Віха values in TEMPLATE.md order, then any others met on cards
     * @param  array<string, array{number: string, path: ?string, title: ?string, cards: list<string>}>  $decisions
     */
    public function __construct(
        public readonly string $dir,
        public readonly bool $directoryMissing,
        public readonly array $cards,
        public readonly array $milestones,
        public readonly array $decisions,
        public readonly ?TaskDates $dates,
        public readonly ?string $datesReason,
    ) {}

    public static function build(string $dir, ?string $datesFile): self
    {
        $dir = rtrim($dir, '/');
        if (! is_dir($dir)) {
            return new self($dir, true, [], [], [], null, null);
        }

        $corpus = TaskCorpus::load($dir);
        [$dates, $datesReason] = $datesFile !== null && is_file($datesFile)
            ? TaskDates::resolve($datesFile)
            : [null, 'файлу дат немає'];

        $summaries = self::summaries($corpus);
        $byId = $corpus->byId();
        $decisions = self::decisionFiles(dirname($dir).'/decisions');

        $blocks = [];
        foreach ($byId as $id => $card) {
            foreach ($card->dependencyIds() as $dep) {
                $blocks[$dep][] = $id;
            }
        }

        $cards = [];
        foreach ($byId as $id => $card) {
            $ref = fn (string $other) => [
                'id' => $other,
                'label' => isset($byId[$other]) ? $byId[$other]->label() : null,
                'status' => isset($byId[$other]) ? $byId[$other]->status() : null,
                'known' => isset($byId[$other]),
            ];
            $numbers = self::decisionNumbers($card->value('Контекст'));
            foreach ($numbers as $n) {
                $decisions[$n] ??= ['number' => $n, 'path' => null, 'title' => null, 'cards' => []];
                $decisions[$n]['cards'][] = $id;
            }

            $cards[] = [
                'id' => $id,
                'label' => $card->label(),
                'status' => $card->status(),
                'kind' => $card->value('Вид'),
                'milestone' => $card->value('Віха'),
                'executor' => $card->executor(),
                'path' => $card->path,
                'summary' => $summaries[$id] ?? null,
                'ownerCheck' => $card->ownerCheck,
                'browser' => $card->browserCheck === null ? null : ['summary' => BrowserCheck::summary($card->browserCheck)],
                'dependsOn' => array_map($ref, $card->dependencyIds()),
                'blocks' => array_map($ref, $blocks[$id] ?? []),
                'decisions' => $numbers,
                'history' => self::history($dates, $id),
            ];
        }

        $milestones = $corpus->template?->list('Віха') ?? [];
        foreach ($cards as $c) {
            if ($c['milestone'] !== '' && ! in_array($c['milestone'], $milestones, true)) {
                $milestones[] = $c['milestone'];
            }
        }

        return new self($dir, false, $cards, $milestones, $decisions, $dates, $datesReason);
    }

    /** The whole file of one card, read now; null when there is no such card. */
    public function text(string $id): ?string
    {
        foreach ($this->cards as $c) {
            if ($c['id'] === $id) {
                $file = $this->dir.'/'.basename($c['path']);

                return is_file($file) ? (string) file_get_contents($file) : null;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function card(string $id): ?array
    {
        foreach ($this->cards as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }

        return null;
    }

    /**
     * `null` when there is no dates file or the card has no row in it; otherwise the age
     * facts and, apart from them, the executor's claim (`work`, null for an old row format).
     *
     * @return array<string, mixed>|null
     */
    private static function history(?TaskDates $dates, string $id): ?array
    {
        $row = $dates?->rows[$id] ?? null;
        if ($row === null) {
            return null;
        }

        $work = null;
        if ($row['work'] !== null) {
            $agents = [];
            $seconds = null;
            $missing = 0;
            $texts = [];
            foreach ($row['work'] as $entry) {
                foreach ($entry['agents'] as $agent) {
                    $agents[$agent] = $agent;
                }
                if ($entry['duration'] !== null) {
                    $seconds = ($seconds ?? 0) + $entry['duration'];
                }
                if ($entry['duration'] === null) {
                    $missing++;
                }
                if ($entry['duration'] === null && $entry['durationText'] !== '') {
                    $texts[] = $entry['durationText'];
                }
            }
            $work = ['agents' => array_values($agents), 'seconds' => $seconds, 'missing' => $missing, 'unparsed' => $texts, 'entries' => $row['work']];
        }

        return [
            'created' => $row['created'],
            'closed' => $row['closed'],
            'commits' => $row['commits'],
            'codeHashes' => $row['codeHashes'],
            'work' => $work,
            // P-495: seconds spent in test RUNS and how many there were, from the run log. Null, never
            // a nought: a card we know of no run for says nothing, a card with 0 would be making a claim.
            'tested' => $row['tested'] ?? null,
        ];
    }

    /**
     * ID => the paragraph that starts with `**Просто.**` in the card's OVERVIEW.md entry.
     *
     * @return array<string, string>
     */
    private static function summaries(TaskCorpus $corpus): array
    {
        $file = $corpus->dir.'/OVERVIEW.md';
        if (! is_file($file)) {
            return [];
        }
        $lines = preg_split('/\r\n|\n/', (string) file_get_contents($file));
        $out = [];
        foreach ($corpus->overview as $id => $starts) {
            $paragraph = [];
            $inside = false;
            for ($i = $starts[0]; $i < count($lines); $i++) {
                $text = $lines[$i];
                if (str_starts_with($text, '#') || $text === '---') {
                    break;
                }
                if (! $inside && str_starts_with($text, '**Просто.**')) {
                    $inside = true;
                    $text = trim(substr($text, strlen('**Просто.**')));
                } elseif ($inside && trim($text) === '') {
                    break;
                }
                if ($inside) {
                    $paragraph[] = trim($text);
                }
            }
            if ($paragraph !== []) {
                $out[$id] = trim(implode(' ', $paragraph));
            }
        }

        return $out;
    }

    /** @return list<string> ADR numbers named in a Контекст line, as `0030` */
    public static function decisionNumbers(string $context): array
    {
        preg_match_all('#docs/decisions/(\d{4})-[\w.-]+\.md|ADR\s+(\d{4})#u', $context, $m, PREG_SET_ORDER);
        $numbers = [];
        foreach ($m as $hit) {
            $n = $hit[2] ?? '' ?: $hit[1];
            $numbers[$n] = $n;
        }
        ksort($numbers);

        return array_values($numbers);
    }

    /** @return array<string, array{number: string, path: ?string, title: ?string, cards: list<string>}> */
    private static function decisionFiles(string $dir): array
    {
        $out = [];
        foreach (is_dir($dir) ? scandir($dir) : [] as $file) {
            if (! preg_match('/^(\d{4})-.+\.md$/', $file, $m)) {
                continue;
            }
            $first = (string) strtok((string) file_get_contents($dir.'/'.$file), "\n");
            $out[$m[1]] = [
                'number' => $m[1],
                'path' => TaskCorpus::displayPath($dir.'/'.$file),
                'title' => preg_match('/^#\s*(?:ADR\s+\d{4}:\s*)?(.*)$/u', $first, $t) ? trim($t[1]) : null,
                'cards' => [],
            ];
        }

        return $out;
    }
}
