<?php

namespace App\Support\Docs;

/** Everything `docs:tasks:check` reads from one tasks directory. */
final class TaskCorpus
{
    /** Files in the cards directory that are known not to be cards (docs/tasks/M-12). */
    public const NOT_CARDS = ['README', 'TEMPLATE', 'OVERVIEW', 'MILESTONES', 'REPORT', 'BACKLOG', 'DATES', 'OWNER-CHECKS'];

    /**
     * @param  array<string, TaskCard>  $cards  keyed by file name, sorted
     * @param  array<string, list<int>>  $overview  ID => line numbers of its `### ID` entries
     * @param  list<Finding>  $loadFindings
     */
    public function __construct(
        public readonly string $dir,
        public readonly array $cards,
        public readonly ?TaskBoard $board,
        public readonly ?TaskTemplate $template,
        public readonly array $overview,
        public readonly string $overviewPath,
        public readonly array $loadFindings,
        /** @var array<string, list<array{line: int, label: ?string, status: ?string}>> ID => parsed `### ID — Ярлик · статус` headings, same lines as $overview */
        public readonly array $overviewHeadings = [],
    ) {}

    public static function displayPath(string $absolute): string
    {
        $base = rtrim(base_path(), '/').'/';

        return str_starts_with($absolute, $base) ? substr($absolute, strlen($base)) : $absolute;
    }

    public static function load(string $dir): self
    {
        $dir = rtrim($dir, '/');
        $parser = new TaskCardParser;
        $findings = [];
        $cards = [];

        $files = is_dir($dir) ? scandir($dir) : [];
        foreach ($files as $file) {
            if (TaskCardParser::idFromFileName($file) === null) {
                // M-12: a `.md` that is neither a known non-card nor a card is named, never passed over.
                if (str_ends_with($file, '.md') && is_file($dir.'/'.$file) && ! in_array(substr($file, 0, -3), self::NOT_CARDS, true)) {
                    $findings[] = new Finding('input', Finding::BLOCK, self::displayPath($dir.'/'.$file), 1, "[{$file}] is not a known non-card file and its name is not `<letter>-<two or more digits>-<slug>.md`: the check does not read it as a card");
                }

                continue;
            }
            $cards[$file] = $parser->parse($file, $dir.'/'.$file, self::displayPath($dir.'/'.$file));
        }
        ksort($cards, SORT_STRING);

        $board = null;
        $readme = $dir.'/README.md';
        if (! is_file($readme)) {
            $findings[] = new Finding('input', Finding::BLOCK, self::displayPath($readme), 1, 'README.md not found: nothing to compare the cards against');
        } else {
            $board = TaskBoard::parse(self::displayPath($readme), (string) file_get_contents($readme));
            if ($board === null) {
                $findings[] = new Finding('input', Finding::BLOCK, self::displayPath($readme), 1, 'no board table (a row starting with "| ID |") found');
            }
        }

        $template = null;
        $templatePath = $dir.'/TEMPLATE.md';
        if (! is_file($templatePath)) {
            $findings[] = new Finding('input', Finding::BLOCK, self::displayPath($templatePath), 1, 'TEMPLATE.md not found: the value lists come from it');
        } else {
            $template = TaskTemplate::parse((string) file_get_contents($templatePath));
            foreach (['Вид', 'Віха', 'Статус'] as $key) {
                if ($template->list($key) === []) {
                    $findings[] = new Finding('input', Finding::BLOCK, self::displayPath($templatePath), 1, "TEMPLATE.md has no value list for [{$key}]");
                }
            }
        }

        $overview = [];
        $headings = [];
        $overviewPath = $dir.'/OVERVIEW.md';
        if (! is_file($overviewPath)) {
            $findings[] = new Finding('input', Finding::BLOCK, self::displayPath($overviewPath), 1, 'OVERVIEW.md not found');
        } else {
            foreach (preg_split('/\r\n|\n/', (string) file_get_contents($overviewPath)) as $i => $line) {
                if (preg_match('/^###\s+([A-Z]-\d{2,})\b/', $line, $m)) {
                    $overview[$m[1]][] = $i + 1;
                    $headings[$m[1]][] = ['line' => $i + 1] + self::splitHeading($line);
                }
            }
        }

        return new self($dir, $cards, $board, $template, $overview, self::displayPath($overviewPath), $findings, $headings);
    }

    /**
     * `### P-26 — Ярлик · статус`: the label is between the first dash and the LAST
     * ` · `, the status is what follows it. A null part means the heading lacks it.
     *
     * @return array{label: ?string, status: ?string}
     */
    public static function splitHeading(string $line): array
    {
        if (! preg_match('/^###\s+[A-Z]-\d{2,}\s+—\s+(.*)$/u', $line, $m)) {
            return ['label' => null, 'status' => null];
        }
        $rest = trim($m[1]);
        $dot = mb_strrpos($rest, ' · ');
        if ($dot === false) {
            return ['label' => $rest, 'status' => null];
        }

        return ['label' => trim(mb_substr($rest, 0, $dot)), 'status' => trim(mb_substr($rest, $dot + 3))];
    }

    /** @return array<string, TaskCard> keyed by ID */
    public function byId(): array
    {
        $map = [];
        foreach ($this->cards as $card) {
            $map[$card->id] = $card;
        }

        return $map;
    }
}
