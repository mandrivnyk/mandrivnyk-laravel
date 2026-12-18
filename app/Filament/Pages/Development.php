<?php

namespace App\Filament\Pages;

use App\Access\PowerLayout;
use App\Support\Deps\DependencyAudit;
use App\Support\Docs\DailyNumbers;
use App\Support\Docs\DailyReport;
use App\Support\Docs\OutwardChannels;
use App\Support\Docs\OwnerCheckList;
use App\Support\Docs\ProjectStanding;
use App\Support\Docs\TaskCard;
use App\Support\Docs\TaskCatalogue;
use App\Support\Docs\TaskCorpus;
use App\Support\Docs\TaskDatesChoice;
use App\Support\Docs\TaskDatesRefresh;
use App\Support\Docs\TaskDurationReport;
use App\Support\Docs\TestCorpus;
use App\Support\Docs\UnpushedCommits;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Tests\Feature\Admin\DevelopmentPageWeightTest;
use UnitEnum;

/**
 * docs/tasks/P-81-development-screen.md, ADR 0030: the cards of `docs/tasks`, read and
 * never written. A page, not a resource: there is no model and no table behind it, and it
 * lives in `app/Filament/Pages`, not in a module, because development is not a part of the
 * business (ADR 0004).
 *
 * Reading goes through `App\Support\Docs\TaskCatalogue`, which sits on the same
 * `TaskCorpus` the `docs:tasks:check` command uses. Nothing is cached: the files are
 * read on every request. The only writable things here are the filters in the URL.
 * Access is the full-access role (ADR 0028); the page reads nothing from the business.
 */
class Development extends Page
{
    protected string $view = 'filament.pages.development';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCodeBracket;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Розробка');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Розробка');
    }

    protected static ?string $slug = 'development';

    /** A group of its own, sorted after every group and every item of the business screens. */
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('Проєкт');
    }

    protected static ?int $navigationSort = 1000;

    #[Url(as: 'kind', except: '')]
    public string $kind = '';

    #[Url(as: 'status', except: '')]
    public string $status = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'card', except: '')]
    public string $cardId = '';

    /**
     * P-181: the default of a milestone section in the list "Усі картки". Named here, not left
     * to fall out of how the view was written: the open cards are already gathered at the top
     * ("Чекає на людину"), so the list is a table of contents of milestones and starts folded.
     */
    public const SECTIONS_OPEN_BY_DEFAULT = false;

    /**
     * P-181: the milestones the person opened, in the address (`?open[]=процес`) so the link
     * reproduces the view. A fifth address-bound value next to kind, status, q and card; it is
     * not a user setting, which is why it is not in `users` (P-158). Keys come from
     * sectionKey(). It only matters while no filter is active: see sectionIsOpen().
     *
     * @var list<string>
     */
    #[Url(as: 'open', except: [])]
    public array $open = [];

    /** ADR 0028: no role, no screen — and no menu entry, which Filament derives from this. */
    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    public function getSubheading(): ?string
    {
        return __('Картки з репозиторію, лише читання. Змінити картку можна тільки у її файлі.');
    }

    #[Computed]
    public function catalogue(): TaskCatalogue
    {
        return TaskCatalogue::build((string) config('development.tasks_dir'), $this->datesChoice()->path);
    }

    /**
     * M-14: the newer of the committed file and the one the button writes. Computed, so
     * the choice and the catalogue agree within a request and the screen can name the
     * file it actually read.
     */
    #[Computed]
    public function datesChoice(): TaskDatesChoice
    {
        return TaskDatesChoice::newer(
            (string) config('development.dates_file'),
            (string) config('development.dates_file_fresh'),
        );
    }

    /**
     * M-14: rebuild the commit data without leaving the screen. It writes to
     * `storage/app`, never to the repository, and the result replaces nothing that is
     * committed. A failure is said in words — an absent git included — rather than
     * swallowed.
     */
    public function refreshDates(): void
    {
        abort_unless(static::canAccess(), 403);

        $result = TaskDatesRefresh::run();

        unset($this->datesChoice, $this->catalogue, $this->standing);

        $notification = Notification::make()->body($result->message);
        $result->ok ? $notification->success()->send() : $notification->danger()->persistent()->send();
    }

    /** P-373: commits of main that exist only here; read from git on every request, never cached. */
    #[Computed]
    public function unpushed(): UnpushedCommits
    {
        return UnpushedCommits::measure((string) config('development.git_root'));
    }

    /** P-408: whether each way out has its values; presence only, no network, never a value. @return list<OutwardChannels> */
    #[Computed]
    public function channels(): array
    {
        return OutwardChannels::all();
    }

    /** P-374: [verdict, sentence] of the last `deps:audit`; read from its file, never a network call per request. */
    #[Computed]
    public function dependencies(): array
    {
        return DependencyAudit::verdict(DependencyAudit::stored((string) config('dependency-audit.result_file')));
    }

    /** P-82: waiting, modules and returns; independent of the filters of the card list. */
    #[Computed]
    public function standing(): ProjectStanding
    {
        return ProjectStanding::build($this->catalogue, (string) config('development.milestones_file'));
    }

    /**
     * P-231: the owner checks by place, exactly as docs/tasks/OWNER-CHECKS.md groups them.
     * The grouping is OwnerCheckList::group() and nothing else; this page only reads it.
     * The corpus is read from the files again (no database, nothing cached), because the
     * catalogue keeps array rows and not the cards the grouping works on.
     *
     * @return array{groups: list<array{key: string, cards: list<TaskCard>}>, review: int}
     */
    #[Computed]
    public function ownerChecks(): array
    {
        return OwnerCheckList::group(TaskCorpus::load(rtrim((string) config('development.tasks_dir'), '/')));
    }

    /**
     * P-399: the test files as they lie on disk now. Read from the files on every request and
     * never cached, and nothing is started: the number it gives is "methods in the files", not
     * the cases of a run (see TestCorpus).
     */
    #[Computed]
    public function tests(): TestCorpus
    {
        return TestCorpus::load((string) config('development.tests_dir'));
    }

    /**
     * P-531: the files whose method names are IN the markup, by their path inside tests/.
     *
     * The screen lists every test method it finds, and on 28.10 that was 4 853 of them: the markup
     * reached 1 050 924 bytes against the ceiling of one mebibyte that P-403 set and the owner
     * refused to raise. So the names wait: a file carries its count always and its names only once
     * someone opens it. Nothing is cached and nothing is run - the reader is the same TestCorpus.
     *
     * @var list<string>
     */
    public array $openTestFiles = [];

    /** Opens a file's names, or closes them again: the summary click goes through here. */
    public function toggleTestFile(string $path): void
    {
        $at = array_search($path, $this->openTestFiles, true);
        if ($at === false) {
            $this->openTestFiles[] = $path;

            return;
        }
        unset($this->openTestFiles[$at]);
        $this->openTestFiles = array_values($this->openTestFiles);
    }

    /** P-231: a screen address only for a group keyed by one; "Дивитися нічого", "Інше" and a quoted name have none. */
    public function ownerCheckUrl(string $key): ?string
    {
        return str_starts_with($key, '/admin') ? url($key) : null;
    }

    public function ownerCheckWhere(TaskCard $card): HtmlString
    {
        return $this->ownerCheckHtml(OwnerCheckList::where($card->ownerCheck) ?? __('**Де:** (рядка «Де» немає)'));
    }

    public function ownerCheckWhat(TaskCard $card): HtmlString
    {
        return $this->ownerCheckHtml(OwnerCheckList::what($card->ownerCheck) ?? __('**Що:** (рядка «Що» окремим абзацом немає, див. картку)'));
    }

    /** @return list<string> */
    public function kinds(): array
    {
        return $this->distinct('kind');
    }

    /** @return list<string> */
    public function statuses(): array
    {
        return $this->distinct('status');
    }

    /**
     * Cards that pass the filters, grouped by milestone in the order of the list in TEMPLATE.md.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function groups(): array
    {
        $needle = mb_strtolower(trim($this->search));
        $groups = [];
        foreach ($this->catalogue->milestones as $m) {
            $groups[$m] = [];
        }
        foreach ($this->catalogue->cards as $c) {
            if (($this->kind !== '' && $c['kind'] !== $this->kind) || ($this->status !== '' && $c['status'] !== $this->status)) {
                continue;
            }
            if ($needle !== '' && ! str_contains(mb_strtolower($c['id'].' '.$c['label'].' '.($c['summary'] ?? '')), $needle)) {
                continue;
            }
            $groups[$c['milestone']][] = $c;
        }

        return array_filter($groups, fn (array $cards) => $cards !== []);
    }

    /** P-181: the milestone as it travels in the address; the empty one ("без віхи") needs a token. */
    public static function sectionKey(string $milestone): string
    {
        return $milestone === '' ? '~' : $milestone;
    }

    /** P-181: a search or a filter is in force, so every section shown holds a match. */
    public function filtering(): bool
    {
        return trim($this->search) !== '' || $this->kind !== '' || $this->status !== '';
    }

    /**
     * P-181: folding never hides what was found. Under a search or a filter groups() already
     * keeps only sections with matches, and all of them are open; otherwise the address decides.
     * The open card needs no rule of its own: with ?card= the card is shown instead of the
     * list, and its way back (backUrl) opens the milestone it lies in.
     */
    public function sectionIsOpen(string $milestone): bool
    {
        if ($this->filtering()) {
            return true;
        }

        return in_array(static::sectionKey($milestone), $this->open, true) !== static::SECTIONS_OPEN_BY_DEFAULT;
    }

    public function toggleSection(string $key): void
    {
        $this->open = in_array($key, $this->open, true)
            ? array_values(array_diff($this->open, [$key]))
            : [...$this->open, $key];
    }

    /** P-181: from the card back to the list with the card's own milestone open. */
    public function backUrl(?array $card): string
    {
        return $card === null ? static::getUrl() : static::getUrl(['open' => [static::sectionKey($card['milestone'])]]);
    }

    /** @return array<string, mixed>|null */
    public function openCard(): ?array
    {
        return $this->cardId === '' ? null : $this->catalogue->card($this->cardId);
    }

    public function openCardHtml(): ?HtmlString
    {
        $text = $this->cardId === '' ? null : $this->catalogue->text($this->cardId);

        return $text === null ? null : new HtmlString(Str::markdown($text, ['html_input' => 'escape', 'allow_unsafe_links' => false]));
    }

    /** P-180: the owner-check section of a card, as the markdown of the card itself is shown. */
    public function ownerCheckHtml(string $text): HtmlString
    {
        return new HtmlString(Str::markdown($text, ['html_input' => 'escape', 'allow_unsafe_links' => false]));
    }

    /**
     * P-510: the daily reports, newest first. The screen READS them (ADR 0030 §1) and recomputes
     * nothing: every number in a report describes THAT day and is frozen in its file, so the date is
     * its own signature (§3). Thirty-five days of full text would make this screen unusable, so only
     * the newest one is shown whole and the rest are a list of dates.
     *
     * @return list<array{date: string, title: string, path: string}>
     */
    public function dailyReports(): array
    {
        $days = [];
        foreach ((array) glob(config('development.daily_dir', base_path(DailyReport::DIRECTORY)).'/*.md') as $path) {
            $date = basename((string) $path, '.md');
            if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $date)) {
                $days[] = ['date' => $date, 'title' => DailyReport::title($date), 'path' => (string) $path];
            }
        }
        usort($days, fn (array $a, array $b): int => $b['date'] <=> $a['date']);

        return $days;
    }

    public function latestDailyReportHtml(): ?HtmlString
    {
        $latest = $this->dailyReports()[0] ?? null;

        return $latest === null ? null : $this->dailyReportHtml($latest);
    }

    /**
     * P-585: the text of ONE day, for the accordion that now holds every day and not only the newest.
     *
     * It reads the file on every draw, as the newest one always did (ADR 0030 §1: the screen reads and
     * recomputes nothing), and the whole set is cheap: 42 reports were 38 882 bytes of markdown and
     * 42 328 of html, about 1 KB a day (measured 2026-11-01). The page itself was 721 KB of a 1 MiB
     * ceiling that {@see DevelopmentPageWeightTest} holds, so the whole corpus
     * fits with room to spare - and grows by that kilobyte a day, which is the number to watch.
     *
     * @param  array{date: string, title: string, path: string}  $report
     */
    public function dailyReportHtml(array $report): HtmlString
    {
        $text = (string) file_get_contents($report['path']);

        return new HtmlString(Str::markdown($text, ['html_input' => 'escape', 'allow_unsafe_links' => false]));
    }

    /**
     * P-586: the shape of the dynamics chart - points, not pictures. The view draws what this returns and decides
     * nothing; the numbers come from {@see DailyNumbers} over the committed reports, so the chart and the text of
     * the same day cannot disagree (ADR 0030 §1: the screen reads, it does not recompute).
     *
     * Measured on 2026-11-01 over 41 days: the peak of closed cards is 52 on 10-14, of commits 193 on 10-18, and
     * not one day of the 41 is missing a number - every «—» in a report is an empty list, which is a zero that was
     * measured, not a silence. A day that really said nothing would be a GAP here, never a floor.
     *
     * @return array{days: list<array<string, mixed>>, max: int, lines: array<string, string>, ticks: list<array{x: float, label: string}>, grid: list<array{y: float, label: int}>, peak: array<string, mixed>}|null
     */
    public function dailyChart(): ?array
    {
        $days = DailyNumbers::series($this->dailyReports());
        if (count($days) < 2) {
            return null;   // one point is not a trend, and the eye sees the number in the report itself
        }

        $max = 0;
        foreach ($days as $day) {
            $max = max($max, (int) $day['closed'], (int) $day['written'], (int) $day['code']);
        }
        $max = max($max, 1);

        [$left, $right, $top, $bottom] = [44.0, 952.0, 12.0, 196.0];
        $step = (float) (count($days) > 1 ? ($right - $left) / (count($days) - 1) : 0);
        $y = fn (?int $value): float => $bottom - ($bottom - $top) * ((int) $value) / $max;

        $lines = [];
        foreach (['closed', 'written', 'code'] as $key) {
            $points = [];
            foreach ($days as $i => $day) {
                // A null is a hole in the knowledge: the line breaks rather than dropping to the floor.
                if ($day[$key] === null) {
                    continue;
                }
                $points[] = round($left + $i * $step, 1).','.round($y($day[$key]), 1);
            }
            $lines[$key] = implode(' ', $points);
        }

        $ticks = [];
        $every = (int) max(1, ceil(count($days) / 8));
        foreach ($days as $i => $day) {
            if ($i % $every === 0 || $i === count($days) - 1) {
                $ticks[] = ['x' => round($left + $i * $step, 1), 'label' => substr($day['date'], 8, 2).'.'.substr($day['date'], 5, 2)];
            }
        }

        $grid = [];
        foreach ([0, 1, 2, 3, 4] as $n) {
            $value = (int) round($max * $n / 4);
            $grid[] = ['y' => round($y($value), 1), 'label' => $value];
        }

        $peak = ['closed' => null, 'written' => null, 'code' => null];
        foreach (['closed', 'written', 'code'] as $key) {
            foreach ($days as $day) {
                if ($peak[$key] === null || (int) $day[$key] > (int) $peak[$key][$key]) {
                    $peak[$key] = $day;
                }
            }
        }

        return ['days' => $days, 'max' => $max, 'lines' => $lines, 'ticks' => $ticks, 'grid' => $grid, 'peak' => $peak];
    }

    public function cardUrl(string $id): string
    {
        return static::getUrl(['card' => $id]);
    }

    /** P-355: one format for a duration on the screen, the one the duration report prints. */
    public static function duration(?int $seconds): string
    {
        return $seconds === null ? '' : TaskDurationReport::human($seconds);
    }

    /**
     * P-355: the sum of the executors' own durations over the cards of a section and how
     * much of the section it covers. A card counts as covered when at least one of its code
     * commits carries a readable duration; the rest are not estimated and not counted as zero.
     * The figure is a self-report (ADR 0030, item 4), never mixed with the age of a card.
     *
     * @param  list<array<string, mixed>>  $cards
     * @return array{seconds: int, covered: int, total: int}
     */
    public static function sectionDuration(array $cards): array
    {
        $seconds = $covered = 0;
        foreach ($cards as $c) {
            $s = $c['history']['work']['seconds'] ?? null;
            if ($s !== null) {
                $seconds += $s;
                $covered++;
            }
        }

        return ['seconds' => $seconds, 'covered' => $covered, 'total' => count($cards)];
    }

    /** @return list<string> */
    private function distinct(string $key): array
    {
        $values = array_values(array_unique(array_filter(array_column($this->catalogue->cards, $key), fn ($v) => $v !== '')));
        sort($values);

        return $values;
    }
}
