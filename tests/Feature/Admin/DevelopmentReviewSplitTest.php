<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Docs\BrowserCheck;
use App\Support\Docs\ProjectStanding;
use App\Support\Docs\TaskCatalogue;
use App\Support\Docs\TaskChecker;
use App\Support\Docs\TaskCorpus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-263-the-queue-does-not-show-what-is-already-checked.md. "Чекає на людину" is cut by
 * ProjectStanding::$reviewSplit: a card with a `## Перевірка в браузері…` section stands in the
 * first group, one without it in the second, and inside the first the closing line of the section
 * says whether anything is left to the owner. Fixture cards are copied from tests/Fixtures/Docs/valid;
 * the numbers below are the fixture's own, never the numbers of the real board.
 *
 * A-01 review, no browser section. A-02 review, "Власникові не лишається нічого."
 * A-03 review, "Лишається власникові: …". A-04 review, a browser section with no closing line.
 */
class DevelopmentReviewSplitTest extends TestCase
{
    use RefreshDatabase;

    private const DATED_HEADING = '## Перевірка в браузері, 2026-10-13 (сесія на ПК)';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/dev-split-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (glob(__DIR__.'/../../Fixtures/Docs/valid/*.md') as $file) {
            copy($file, $this->dir.'/'.basename($file));
        }
        config(['development.tasks_dir' => $this->dir, 'development.dates_file' => $this->dir.'/DATES.tsv']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    private function review(string $file, string $tail): void
    {
        $path = $this->dir.'/'.$file;
        $text = preg_replace('/^Статус:.*$/mu', 'Статус:       review', file_get_contents($path));
        file_put_contents($path, rtrim($text)."\n\n## Перевірка власником\n\n**Де:** `/admin/orders`.\n\n**Що:** чи видно.\n\n".$tail);
    }

    private function cards(): void
    {
        $this->review('A-01-base.md', '');
        $this->review('A-02-second.md', self::DATED_HEADING."\n\nПодивився.\n\n**Власникові не лишається нічого.**\n");
        $this->review('A-03-third.md', self::DATED_HEADING."\n\nПодивився.\n\n**Лишається власникові:** вигляд кнопки на\nвузькому екрані.\n");
        $this->review('A-04-fourth.md', self::DATED_HEADING."\n\nПодивився, але підсумку не написав.\n");
    }

    private function standing(): ProjectStanding
    {
        return ProjectStanding::build(TaskCatalogue::build($this->dir, null), null);
    }

    /** @return array<string, list<string>> */
    private function split(): array
    {
        return array_map(fn ($cards) => array_column($cards, 'id'), $this->standing()->reviewSplit);
    }

    private function html(): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())
            ->get('/admin/development')->assertOk()->getContent();
    }

    public function test_a_card_with_a_browser_section_stands_in_the_first_group_and_one_without_it_in_the_second(): void
    {
        $this->cards();

        $this->assertSame(
            ['nothing' => ['A-02'], 'remains' => ['A-03'], 'unsummarised' => ['A-04'], 'unchecked' => ['A-01']],
            $this->split(),
        );
    }

    public function test_the_two_groups_add_up_to_the_review_count_and_each_card_stands_once(): void
    {
        $this->cards();
        $standing = $this->standing();
        $ids = array_merge(...array_values($this->split()));

        $this->assertCount(count($standing->waitingReview), $ids);
        $this->assertSame(array_column($standing->waitingReview, 'id'), collect($ids)->sort()->values()->all());
        $this->assertSame(4, count($standing->waitingReview));
    }

    public function test_a_heading_with_a_date_and_brackets_is_recognised_by_its_beginning(): void
    {
        $this->cards();

        $this->assertContains('A-02', $this->split()['nothing']);
        $this->assertTrue(\App\Support\Docs\TaskCardParser::isBrowserCheckHeading('Перевірка в браузері, 2026-10-13 (сесія на ПК)'));
        $this->assertTrue(\App\Support\Docs\TaskCardParser::isBrowserCheckHeading('Перевірка в браузері'));
        $this->assertFalse(\App\Support\Docs\TaskCardParser::isBrowserCheckHeading('Перевірка в браузерах'));
        $this->assertFalse(\App\Support\Docs\TaskCardParser::isBrowserCheckHeading('Перевірка власником приймання, 2026-10-13'));
    }

    public function test_the_section_is_taken_from_the_card_body_and_not_from_a_fenced_example(): void
    {
        $this->review('A-01-base.md', "```\n".self::DATED_HEADING."\n**Власникові не лишається нічого.**\n```\n");

        $this->assertSame(['A-01'], $this->split()['unchecked']);
    }

    public function test_removing_the_section_from_a_card_moves_it_to_the_second_group(): void
    {
        $this->cards();
        $path = $this->dir.'/A-02-second.md';
        file_put_contents($path, str_replace(self::DATED_HEADING, '## Подивився', (string) file_get_contents($path)));

        $this->assertSame(['A-01', 'A-02'], $this->split()['unchecked']);
        $this->assertSame([], $this->split()['nothing']);
    }

    public function test_both_forms_of_the_closing_line_are_read(): void
    {
        $nothing = BrowserCheck::summary("Текст.\n\n**Власникові не лишається нічого.**\n");
        $remains = BrowserCheck::summary("Текст.\n\n**Лишається власникові:** кнопка на\nвузькому екрані.\n\nІнше.");

        $this->assertSame(['kind' => BrowserCheck::NOTHING, 'text' => ''], $nothing);
        $this->assertSame(['kind' => BrowserCheck::REMAINS, 'text' => 'кнопка на вузькому екрані.'], $remains);
    }

    public function test_no_line_both_lines_or_an_empty_remainder_is_no_summary(): void
    {
        $this->assertNull(BrowserCheck::summary('Власникові не лишається нічого, так мені здається.'));
        $this->assertNull(BrowserCheck::summary("**Власникові не лишається нічого.**\n\n**Лишається власникові:** x"));
        $this->assertNull(BrowserCheck::summary('**Лишається власникові:**'));
        $this->assertNull(BrowserCheck::summary(null));
    }

    public function test_the_screen_shows_both_groups_with_their_own_numbers_and_all_cards(): void
    {
        $this->cards();
        $html = $this->html();

        $this->assertMatchesRegularExpression('#data-review-group="browser">Перевірено в браузері — лишилось прочитати <span class="dev-muted">3</span>#u', $html);
        $this->assertMatchesRegularExpression('#data-review-group="self">Треба подивитись самому <span class="dev-muted">1</span>#u', $html);
        $this->assertStringContainsString('На погляд власника (review) <span class="dev-muted">4</span>', $html);
        preg_match_all('#data-review-card="([^"]+)"#', $html, $m);
        $this->assertSame(['A-02', 'A-03', 'A-04', 'A-01'], $m[1]);
        $this->assertStringContainsString('Лишається власникові: вигляд кнопки на вузькому екрані.', preg_replace('/\s+/u', ' ', $html));
        $this->assertStringNotContainsString('data-review-remains>Лишається власникові: </', $html);
    }

    public function test_an_unchecked_card_is_not_hidden_or_folded_by_default(): void
    {
        $this->cards();
        $html = $this->html();

        $this->assertStringContainsString('data-review-card="A-01"', $html);
        $this->assertDoesNotMatchRegularExpression('#data-review-group="self".{0,400}hidden#su', $html);
        $this->assertDoesNotMatchRegularExpression('#<details[^>]*data-review-details[^>]*\bopen\b#', $html);
    }

    public function test_the_page_asks_the_database_for_nothing_on_account_of_the_split(): void
    {
        $this->cards();
        $user = User::factory()->fullAccess()->create();
        $count = function () use ($user): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user)->get('/admin/development')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $count();
        $withCards = $count();
        foreach (glob($this->dir.'/A-0[234]-*.md') as $f) {
            file_put_contents($f, preg_replace('/^Статус:.*$/mu', 'Статус:       done', (string) file_get_contents($f)));
        }

        $without = $count();
        fwrite(STDERR, "\nP-263 queries: split cards={$withCards} no review cards={$without}\n");
        $this->assertSame($withCards, $without, 'the number of queries does not depend on how many cards are split');
    }

    public function test_the_checker_reports_a_browser_section_without_a_closing_line_and_only_that(): void
    {
        $this->cards();
        $found = array_values(array_filter(
            (new TaskChecker(null, null))->check(TaskCorpus::load($this->dir)),
            fn ($f) => $f->rule === '28',
        ));

        $this->assertCount(1, $found);
        $this->assertStringContainsString('A-04', $found[0]->message);
    }

    public function test_the_checker_is_quiet_when_each_section_ends_with_one_of_the_two_lines(): void
    {
        $this->cards();
        $path = $this->dir.'/A-04-fourth.md';
        file_put_contents($path, rtrim((string) file_get_contents($path))."\n\n**Власникові не лишається нічого.**\n");

        $this->assertSame([], array_values(array_filter(
            (new TaskChecker(null, null))->check(TaskCorpus::load($this->dir)),
            fn ($f) => $f->rule === '28',
        )));
    }

    /**
     * The sentinel on the real cards. Until every existing `## Перевірка в браузері…` section
     * ends with one of the two lines this test is red on purpose: the cards are the PC session's text.
     */
    public function test_every_browser_section_of_the_real_cards_ends_with_a_closing_line(): void
    {
        $found = array_filter(
            (new TaskChecker(null, null))->check(TaskCorpus::load(base_path('docs/tasks'))),
            fn ($f) => $f->rule === '28',
        );

        $this->assertSame([], array_map(fn ($f) => $f->path, array_values($found)), count($found).' cards have a browser-check section without a closing line');
    }

    public function test_on_the_real_cards_the_two_groups_add_up_to_review(): void
    {
        $standing = ProjectStanding::build(TaskCatalogue::build(base_path("docs/tasks"), null), null);
        $split = $standing->reviewSplit;

        $this->assertSame(
            count($standing->waitingReview),
            count($split['nothing']) + count($split['remains']) + count($split['unsummarised']) + count($split['unchecked']),
        );
    }
}
