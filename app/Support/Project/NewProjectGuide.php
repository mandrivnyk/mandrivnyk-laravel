<?php

namespace App\Support\Project;

use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Facades\Artisan;

/**
 * docs/tasks/P-383: what the page "Інструкція нового проекту" reads. The text of the instruction is NOT here and NOT
 * in the template: it is the file {@see self::DOCUMENT}, read on every call (ADR 0030 §1, nothing is cached), so the
 * same volume never lies in two places.
 *
 * Two things are taken out of that file by reading it, not typed here: the date of its snapshot, and the figure it
 * printed for each thing we can count today. The page then shows both beside each other, each signed.
 *
 * Three states, none disguised as another (as P-374 does): the file is absent; the file is there but names no
 * single date of snapshot (none, or two that disagree - there is nothing to compare against either way); the file is
 * there with one date. A difference of nought is shown ONLY in the third state, because nought says "the project has
 * not moved from the snapshot", and that is a claim only a dated snapshot can bear.
 *
 * Reads only; writes nothing, asks no network and no database.
 */
final class NewProjectGuide
{
    public const DOCUMENT = 'docs/architecture/new-project-structure.md';

    public const STATE_FULL = 'full';

    public const STATE_NO_DOCUMENT = 'no-document';

    public const STATE_NO_SNAPSHOT = 'no-snapshot';

    /** The word the document puts before its date. Every place where it does is read: see {@see self::snapshotDates()}. */
    private const SNAPSHOT_DATE = '/знімок\s+(\d{4})-(\d{2})-(\d{2})/iu';

    /** @param ?string $documentRoot where the document is looked for; the counts always come from `$root` (a test moves only the document) */
    public function __construct(private readonly ?string $root = null, private readonly ?string $documentRoot = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? base_path(), '/');
    }

    /** The document as it lies on the disk now; null when there is no such file. */
    public function text(): ?string
    {
        $path = rtrim($this->documentRoot ?? $this->root(), '/').'/'.self::DOCUMENT;

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    /**
     * Every date the document signs a snapshot with: each "знімок YYYY-MM-DD" (the head of the file and the table of
     * weights, today), in the order they stand, duplicates kept out. A string that is not a calendar date is not one.
     *
     * @return list<string>
     */
    public function snapshotDates(string $text): array
    {
        preg_match_all(self::SNAPSHOT_DATE, $text, $all, PREG_SET_ORDER);
        $dates = [];
        foreach ($all as $m) {
            if (checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $dates[] = "{$m[1]}-{$m[2]}-{$m[3]}";
            }
        }

        return array_values(array_unique($dates));
    }

    /**
     * @return array{state: string, text: ?string, dates: list<string>, date: ?string}
     *                                                                                 date is set only when the document names exactly one; two that disagree leave it null and stay in `dates`
     */
    public function reading(): array
    {
        $text = $this->text();
        if ($text === null) {
            return ['state' => self::STATE_NO_DOCUMENT, 'text' => null, 'dates' => [], 'date' => null];
        }
        $dates = $this->snapshotDates($text);
        if (count($dates) !== 1) {
            return ['state' => self::STATE_NO_SNAPSHOT, 'text' => $text, 'dates' => $dates, 'date' => null];
        }

        return ['state' => self::STATE_FULL, 'text' => $text, 'dates' => $dates, 'date' => $dates[0]];
    }

    /**
     * The things counted now, each with where the count comes from and, when the document printed a figure for it,
     * that figure, found by a pattern. `snapshot` is null when the document says nothing about it, or says it in
     * words ("три"): the page then prints that it could not be found, it does not guess.
     *
     * @return list<array{key: string, label: string, source: string, live: int, snapshot: ?int}>
     */
    public function figures(?string $text): array
    {
        $out = [];
        foreach ($this->definitions($text) as $key => [$label, $source, $live, $pattern]) {
            $snapshot = null;
            if ($text !== null && $pattern !== null && preg_match($pattern, $text, $m)) {
                $snapshot = (int) $m[1];
            }
            $out[] = ['key' => $key, 'label' => $label, 'source' => $source, 'live' => $live, 'snapshot' => $snapshot];
        }

        return $out;
    }

    /** @return array<string, array{0: string, 1: string, 2: int, 3: ?string}> key => label, source, live, pattern of the document's figure */
    private function definitions(?string $text): array
    {
        $supportDirs = ['app/Support/Docs', 'app/Support/Project', 'app/Support/Deps', 'app/Support/Migrations'];
        $excluded = ($text !== null && preg_match('/`tools\/`\s+без\s+`([^`]+)`/u', $text, $e)) ? $e[1] : null;
        $tools = array_values(array_filter(
            array_map('basename', glob($this->root().'/tools/*') ?: []),
            fn (string $f) => is_file($this->root().'/tools/'.$f),
        ));
        $blueprint = new Blueprint($this->root);
        $appCommands = count(array_filter(Artisan::all(), fn ($c) => str_starts_with($c::class, 'App\\')));
        $appStyles = count(array_filter(FilamentAsset::getStyles(), fn ($s) => $s->getPackage() === 'app'));
        $withModules = 0;
        foreach ($supportDirs as $dir) {
            foreach (glob($this->root().'/'.$dir.'/*.php') ?: [] as $file) {
                $withModules += str_contains((string) file_get_contents($file), 'Modules') ? 1 : 0;
            }
        }

        return [
            'docs-classes' => ['Класи в app/Support/Docs', 'файли *.php теки', $this->files('app/Support/Docs/*.php'), '/`app\/Support\/Docs`\s*\|\s*(\d+)\s+клас/u'],
            'other-classes' => ['Класи в app/Support/{Project,Deps,Migrations}', 'файли *.php трьох тек', $this->files('app/Support/Project/*.php') + $this->files('app/Support/Deps/*.php') + $this->files('app/Support/Migrations/*.php'), '/`app\/Support\/\{Project,Deps,Migrations\}`\s*\|\s*(\d+)\s+клас/u'],
            'tool-classes' => ['Класи приладів разом', 'файли *.php чотирьох тек app/Support', array_sum(array_map(fn ($d) => $this->files($d.'/*.php'), $supportDirs)), '/З\s+\**(\d+)\**\s+класів\s+приладів/u'],
            'modules-mentions' => ['Класи приладів, що згадують Modules', 'файли чотирьох тек app/Support, у тексті яких є слово Modules', $withModules, null],
            'checker-lines' => ['Рядків у TaskChecker', 'app/Support/Docs/TaskChecker.php', $this->lineCount('app/Support/Docs/TaskChecker.php'), '/`TaskChecker`\s*—\s*\**(\d+)\s+рядк(?:и|ів)\**/u'],
            'tools-scripts' => ['Скрипти tools/'.($excluded !== null ? ' без '.$excluded : ''), 'файли теки tools'.($excluded !== null ? ', крім названого в документі' : ''), count(array_diff($tools, $excluded !== null ? [$excluded] : [])), '/`tools\/`\s+без\s+`[^`]+`\s*\|\s*(\d+)\s+скрипт/u'],
            'tools-all' => ['Скрипти tools/ разом', 'файли теки tools', count($tools), null],
            'browser-files' => ['Файли браузерних сценаріїв', 'файли *Test.php теки tests/Browser', $this->files('tests/Browser/*Test.php'), '/`tests\/Browser`\)\s*\|\s*(\d+)\s+файл/u'],
            'agents' => ['Ролі агентів', '.claude/agents/*.md', count($blueprint->agents()), '/агенти\s+`porter`[^|]*\|\s*\d+\s+з\s+(\d+)\s*\|/u'],
            'claude-lines' => ['Рядки CLAUDE.md', 'CLAUDE.md', $this->lineCount('CLAUDE.md'), '/`CLAUDE\.md`\s*\|\s*\**(\d+)\**\s+рядк(?:и|ів)/u'],
            'decisions' => ['Рішення в docs/decisions', 'файли NNNN-*.md', $blueprint->decisions(), '/`docs\/decisions`\s*\|\s*(\d+)\s+ADR/u'],
            'architecture' => ['Документи docs/architecture', 'файли *.md теки', $this->files('docs/architecture/*.md'), '/`docs\/architecture`\s*\|\s*(\d+)\s*\|/u'],
            'cards' => ['Картки docs/tasks', 'файли, які TaskCorpus визнає карткою', $blueprint->cards(), '/`docs\/tasks`\s*\|\s*(\d+)\s+файл/u'],
            'migration-docs' => ['Документи міграції', 'файли *.md у docs/migration', $this->files('docs/migration/*.md'), '/`docs\/migration`\s*\|\s*(\d+)\s*\|/u'],
            'parity-files' => ['Файли паритету знімка', 'файли *.php в app/Modules/Sites/Parity (документ рахує ширше, тож його число тут не звіряється)', $this->files('app/Modules/Sites/Parity/*.php'), null],
            'app-commands' => ['Команди artisan застосунку', 'зареєстровані команди, чий клас у просторі App', $appCommands, null],
            'admin-styles' => ['Стилі адмінки', 'власні таблиці стилів, зареєстровані в Filament', $appStyles, null],
        ];
    }

    private function files(string $glob): int
    {
        return count(glob($this->root().'/'.$glob) ?: []);
    }

    /** Lines the way `wc -l` counts them, plus the last one when it has no newline. */
    private function lineCount(string $relative): int
    {
        $path = $this->root().'/'.$relative;
        if (! is_file($path)) {
            return 0;
        }
        $body = (string) file_get_contents($path);

        return substr_count($body, "\n") + ($body !== '' && ! str_ends_with($body, "\n") ? 1 : 0);
    }
}
