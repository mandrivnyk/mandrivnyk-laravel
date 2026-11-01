<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Docs\ProjectStanding;
use App\Support\Docs\TaskCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-82-where-we-are.md, ADR 0030: the standing of the project on the Розробка
 * tab. Fixture cards (tests/Fixtures/Docs/valid) are copied to a temp directory together
 * with a MILESTONES.md of their own, so nothing here touches docs/tasks.
 *
 * Fixture cards: A-01 done/функція/процес; A-02 done/функція/прокат; A-03 todo/доведення/прокат
 * depends on A-02 (a return); A-04 todo/функція/магазин, no dependencies.
 */
class DevelopmentStandingTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private string $milestones;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/dev-standing-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (glob(__DIR__.'/../../Fixtures/Docs/valid/*.md') as $file) {
            copy($file, $this->dir.'/'.basename($file));
        }
        $this->milestones = $this->dir.'/MILESTONES.md';
        file_put_contents($this->milestones, <<<'MD'
# Modules

| # | Модуль | Стан | Віха |
|---|---|---|---|
| 1 | Process | в роботі | `процес` |
| 2 | Rental | в роботі | `прокат` |
| 3 | **Rental operations** | **схема є, екранів немає** | `прокат` |
| 4 | Store | не почато | `магазин` |
| 5 | **Showcase** | **не почато** | `вітрина` |
| 6 | **Stocksync** | **не почато** | **немає віхи** |
MD);
        config([
            'development.tasks_dir' => $this->dir,
            'development.dates_file' => $this->dir.'/DATES.tsv',
            'development.milestones_file' => $this->milestones,
            // P-399: the section "Тести" lists the real tests/, whose catalogue names (Rental...) are not what these tests look for.
            'development.tests_dir' => $this->dir.'/no-tests',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    private function mutate(string $file, string $search, string $replace): void
    {
        $path = $this->dir.'/'.$file;
        $text = file_get_contents($path);
        $this->assertStringContainsString($search, $text, "fixture {$file} lacks [{$search}]");
        file_put_contents($path, str_replace($search, $replace, $text));
    }

    private function html(): string
    {
        $owner = User::factory()->fullAccess()->create();

        return html_entity_decode($this->actingAs($owner)->get('/admin/development')->assertOk()->getContent(), ENT_QUOTES);
    }

    /** The part of the page that this card adds: from the first standing section to the last. */
    private function standing(string $html): string
    {
        $this->assertSame(1, preg_match('#<section class="dev-standing">.*</section>#s', $html, $m), 'the standing sections are missing');

        return $m[0];
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', strip_tags($html)));
    }

    /** @return list<string> IDs that the report lists as returning cards (column «які» of its section 3) */
    private function reportReturning(string $dir): array
    {
        Artisan::call('docs:tasks:report', ['--path' => $dir, '--today' => '2026-10-03']);
        $section = explode('## 4.', explode('## 3.', Artisan::output())[1])[0];
        $ids = [];
        foreach (explode("\n", $section) as $line) {
            if (preg_match('/^\| [A-Z]-\d{2,} .*\| \d+ \| (.+) \|$/', $line, $m)) {
                foreach (explode(', ', $m[1]) as $id) {
                    $ids[$id] = $id;
                }
            }
        }
        sort($ids);

        return array_values($ids);
    }

    /** @return list<string> */
    private function screenReturning(): array
    {
        $ids = [];
        foreach (ProjectStanding::build(TaskCatalogue::build(config('development.tasks_dir'), null), config('development.milestones_file'))->returns as $row) {
            foreach ($row['cards'] as $c) {
                $ids[$c['id']] = $c['id'];
            }
        }
        sort($ids);

        return array_values($ids);
    }

    private function reviewA04(string $section): void
    {
        $this->mutate('A-04-fourth.md', 'Статус:       todo', 'Статус:       review');
        file_put_contents($this->dir.'/A-04-fourth.md', "\n".$section, FILE_APPEND);
    }

    /** The review row of one card, cut from the real HTTP answer. */
    private function reviewRow(string $id): string
    {
        $this->assertSame(1, preg_match('#<li[^>]*data-review-card="'.$id.'".*?</li>#s', $this->html(), $m), "no review row for {$id}");

        return $m[0];
    }

    public function test_p180_the_review_label_is_a_switch_and_the_id_stays_a_link(): void
    {
        $this->reviewA04("## Перевірка власником\n\nДе: `/admin/orders`. Що: чи видно **кнопку**?\n");

        $row = $this->reviewRow('A-04');

        // the ID is still the link to the whole card
        $this->assertMatchesRegularExpression('#<a class="dev-link" href="[^"]*card=A-04">A-04</a>#', $row);
        // the label is the summary of a native details element, not a second link: it opens from the
        // keyboard and carries its own open/closed state, which a hand-made aria-expanded would only imitate
        $this->assertSame(1, substr_count($row, '<a '), 'the row must hold exactly one link: the ID');
        $this->assertMatchesRegularExpression('#<details class="dev-review-details" data-review-details>\s*<summary class="dev-toggle" data-review-toggle data-card-text>Fourth card</summary>#', $row);
        $this->assertDoesNotMatchRegularExpression('#<details[^>]*\sopen[\s>=]#', $row, 'closed on arrival');
        // the ID link stands outside the summary: a link inside it would fight the toggle
        $this->assertDoesNotMatchRegularExpression('#<summary[^>]*>[^<]*<a #', $row);
        $this->assertMatchesRegularExpression('#</summary>\s*<div class="dev-check dev-text" data-review-check data-card-text>#', $row);
        // the text is already on the page: showing it is the browser's, not a server round-trip
        $this->assertStringContainsString('Де: <code>/admin/orders</code>', $row);
        $this->assertStringContainsString('<strong>кнопку</strong>', $row);
        $this->assertDoesNotMatchRegularExpression('#wire:click|wire:model|\$wire#', $row);
    }

    public function test_p180_the_hidden_text_is_the_cards_own_section_and_nothing_else(): void
    {
        $this->reviewA04("## Перевірка власником\n\nУнікальний текст перевірки.\n\n## Промпт для запуску\n\nІнший розділ.\n");

        $row = $this->reviewRow('A-04');

        $this->assertStringContainsString('Унікальний текст перевірки.', $row);
        $this->assertStringNotContainsString('Інший розділ', $row);
        // a card that is not in review carries no row at all
        $this->assertStringNotContainsString('data-review-card="A-02"', $this->html());
    }

    public function test_p180_a_review_card_without_the_section_says_so_instead_of_opening_onto_nothing(): void
    {
        $this->reviewA04("Просто абзац.\n");

        $row = $this->reviewRow('A-04');

        $this->assertStringContainsString('У картці немає розділу «Перевірка власником»', $row);
    }

    public function test_p180_raw_html_in_the_section_is_escaped(): void
    {
        $this->reviewA04("## Перевірка власником\n\n<script>alert(1)</script> текст\n");

        // the raw answer, not html(): that helper decodes entities, which would undo the escaping under test
        $owner = User::factory()->fullAccess()->create();
        $raw = $this->actingAs($owner)->get('/admin/development')->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $raw);
        $this->assertStringContainsString('&lt;script&gt;alert(1)', $raw);
        $this->assertStringContainsString('текст', $raw);
    }

    public function test_every_declared_module_is_shown_including_empty_and_milestoneless_ones(): void
    {
        $text = $this->text($this->standing($this->html()));

        foreach (['Process', 'Rental', 'Rental operations', 'Store', 'Showcase', 'Stocksync'] as $name) {
            $this->assertStringContainsString($name, $text);
        }
        foreach (['в роботі', 'схема є, екранів немає', 'не почато'] as $state) {
            $this->assertStringContainsString($state, $text);
        }
    }

    public function test_a_module_with_no_cards_is_not_shown_as_done(): void
    {
        $rows = $this->rows($this->standing($this->html()));

        $showcase = $rows['Showcase'];
        $this->assertStringContainsString('не почато', $showcase);
        $this->assertStringContainsString('карток немає', $showcase);
        $this->assertStringNotContainsString('із написаного', $showcase);
        $this->assertDoesNotMatchRegularExpression('/\d+\s*із/u', $showcase);

        $stocksync = $rows['Stocksync'];
        $this->assertStringContainsString('віхи немає', $stocksync);
        $this->assertStringContainsString('не почато', $stocksync);
    }

    public function test_the_declared_state_is_read_and_not_derived_from_cards(): void
    {
        $this->mutate('A-04-fourth.md', 'Статус:       todo', 'Статус:       done');
        $this->assertStringContainsString('не почато', $this->rows($this->standing($this->html()))['Store']);

        file_put_contents($this->milestones, str_replace('| Store | не почато |', '| Store | в роботі |', file_get_contents($this->milestones)));
        $store = $this->rows($this->standing($this->html()))['Store'];
        $this->assertStringContainsString('в роботі', $store);
        $this->assertStringNotContainsString('не почато', $store);
    }

    public function test_every_card_count_carries_the_caption_from_what_is_written(): void
    {
        $rows = $this->rows($this->standing($this->html()));

        $this->assertStringContainsString('1 із написаного: 1', $rows['Process']);
        $this->assertStringContainsString('0 із написаного: 1', $rows['Store']);
        $this->assertStringContainsString('1 із написаного: 2', $rows['Rental']);
        $this->assertStringContainsString('1 із написаного: 2', $rows['Rental operations']);
        $this->assertStringContainsString('віха спільна з: Rental operations', $rows['Rental']);

        $table = $this->standing($this->html());
        foreach ($rows as $name => $row) {
            if (preg_match('/\d+ із /u', $row)) {
                $this->assertStringContainsString('із написаного', $row, $name);
            }
        }
        $this->assertStringContainsString('не з потрібного', $this->text($table));
    }

    public function test_a_card_with_a_milestone_outside_the_list_is_shown_apart_not_dropped(): void
    {
        $this->mutate('A-04-fourth.md', 'Віха:         магазин', 'Віха:         невизначено');

        $text = $this->text($this->standing($this->html()));
        $this->assertStringContainsString('Поза переліком модулів (віха «невизначено»): A-04', $text);
    }

    public function test_a_missing_milestones_file_is_said_in_words_and_invents_no_modules(): void
    {
        unlink($this->milestones);

        $text = $this->text($this->standing($this->html()));
        $this->assertStringContainsString('MILESTONES.md немає', $text);
        $this->assertStringContainsString('Чекає на людину', $text);
        $this->assertStringNotContainsString('Rental', $text);
    }

    /**
     * P-255: ADR 0030 forbids a percent the screen computes, not one a person wrote in a card.
     * Every node that prints text read from a card carries one mark, data-card-text; this cuts
     * exactly those nodes, so a new area that quotes a card is covered by marking it in the view,
     * with no change here. What is left is what the screen says by itself.
     */
    private function ownText(string $html): string
    {
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?><body>'.$this->standing($html).'</body>');
        $xpath = new \DOMXPath($doc);
        // A card's label is quoted text, not the screen's own word - and since P-585 so is the text of a daily
        // report: every day is now on the page, and a report may well say «63 %» about the week it describes.
        // The guard is about what the SCREEN says of its own accord, so both are dropped before it reads.
        foreach (iterator_to_array($xpath->query('//*[@data-card-text] | //*[@data-daily-text]')) as $node) {
            $node->parentNode?->removeChild($node);
        }

        return trim(preg_replace('/\s+/', ' ', $doc->documentElement->textContent));
    }

    public function test_a_percent_written_in_a_card_is_data_and_does_not_turn_the_guard_red(): void
    {
        $this->reviewA04("## Перевірка власником\n\nДе: `/admin/orders`. Що: чи зрозуміло з короткого «30%», що це таке? Застава 50 % від вартості.\n");

        $html = $this->html();
        $this->assertStringContainsString('30%', $this->text($this->standing($html)), 'the card text is on the screen');
        $this->assertDoesNotMatchRegularExpression('/\d\s*%/', $this->ownText($html));
    }

    public function test_a_percent_and_a_general_word_in_a_remains_summary_do_not_turn_the_guard_red(): void
    {
        $this->reviewA04("## Перевірка в браузері, 2026-10-13 (сесія на ПК)\n\nПодивився.\n\n**Лишається власникові:** це 1 493 замовлення, 87 % перенесених, загальний вигляд.\n");

        $html = $this->html();
        $this->assertStringContainsString('87 % перенесених, загальний вигляд', $this->text($this->standing($html)), 'the summary is on the screen');
        $this->assertStringContainsString('data-review-remains data-card-text', $html);
        $this->assertDoesNotMatchRegularExpression('/\d\s*%/', $this->ownText($html));
        $this->assertDoesNotMatchRegularExpression('/(загальн|весь проєкт|готовність проєкту)/ui', $this->ownText($html));
    }

    public function test_a_new_area_marked_in_the_view_is_covered_without_changing_the_guard(): void
    {
        $html = $this->html();
        $html = preg_replace('#(<section class="dev-standing">)#', '$1<aside data-card-text>новий шматок картки: 99%, загальний</aside>', $html, 1);

        $this->assertStringContainsString('99%', $this->text($this->standing($html)));
        $this->assertDoesNotMatchRegularExpression('/\d\s*%/', $this->ownText($html));
        $this->assertDoesNotMatchRegularExpression('/загальн/ui', $this->ownText($html));
    }

    public function test_the_guard_still_sees_the_general_word_the_screen_says_itself(): void
    {
        $html = str_replace('Чекає на людину', 'Чекає на людину, загальний підсумок', $this->html());

        $this->assertMatchesRegularExpression('/загальн/ui', $this->ownText($html));
    }

    public function test_the_guard_still_sees_a_percent_the_screen_prints_itself(): void
    {
        $html = str_replace('Чекає на людину', 'Чекає на людину, готово 40%', $this->html());

        $this->assertMatchesRegularExpression('/\d\s*%/', $this->ownText($html));
    }

    public function test_there_is_no_overall_percent_anywhere(): void
    {
        $html = $this->html();
        $this->assertDoesNotMatchRegularExpression('/\d\s*%/', $this->ownText($html));
        $this->assertDoesNotMatchRegularExpression('/(загальн|весь проєкт|готовність проєкту)/ui', $this->ownText($html));

        $real = base_path('docs/tasks');
        config(['development.tasks_dir' => $real, 'development.dates_file' => $real.'/no-such.tsv', 'development.milestones_file' => $real.'/MILESTONES.md']);
        $realHtml = $this->html();
        $realText = $this->text($this->standing($realHtml));
        $this->assertDoesNotMatchRegularExpression('/\d\s*%/', $this->ownText($realHtml));
        $this->assertStringContainsString('Вітрина прокату', $realText);

        $members = array_merge(
            array_map(fn ($p) => $p->getName(), (new \ReflectionClass(ProjectStanding::class))->getProperties()),
            array_map(fn ($m) => $m->getName(), (new \ReflectionClass(ProjectStanding::class))->getMethods()),
        );
        foreach ($members as $name) {
            $this->assertDoesNotMatchRegularExpression('/percent|total|overall|progress|velocity|speed/i', $name);
        }
    }

    public function test_no_speed_is_shown(): void
    {
        // The screen's OWN words, as in the guards above: a daily report may well write «за тиждень» about the
        // week it describes, and a card's label is quoted too - neither is this screen claiming a speed.
        $text = mb_strtolower($this->ownText($this->html()));

        foreach (['за тиждень', 'на тиждень', 'швидкість', 'карток/тиж'] as $needle) {
            $this->assertStringNotContainsString($needle, $text);
        }
    }

    public function test_returns_are_counted_per_milestone_with_the_rule_of_the_report(): void
    {
        $standing = ProjectStanding::build(TaskCatalogue::build($this->dir, null), $this->milestones);
        $rows = array_column($standing->returns, null, 'milestone');

        $this->assertSame(1, $rows['прокат']['count']);
        $this->assertSame(['A-03'], array_column($rows['прокат']['cards'], 'id'));
        $this->assertSame(['Rental', 'Rental operations'], $rows['прокат']['modules']);
        $this->assertSame(0, $rows['магазин']['count']);
        $this->assertSame(0, $rows['вітрина']['count']);

        $text = $this->text($this->standing($this->html()));
        $this->assertStringContainsString('Повернення до прийнятої роботи', $text);
        $this->assertMatchesRegularExpression('/прокат Rental, Rental operations 1 /u', $text);
    }

    public function test_breaking_the_return_rule_turns_the_report_and_the_screen_red_together(): void
    {
        $this->assertSame(['A-03'], $this->reportReturning($this->dir));
        $this->assertSame(['A-03'], $this->screenReturning());

        $this->mutate('A-03-third.md', 'Вид:          доведення', 'Вид:          функція');
        $this->assertSame([], $this->reportReturning($this->dir));
        $this->assertSame([], $this->screenReturning());

        $this->mutate('A-03-third.md', 'Вид:          функція', 'Вид:          дефект');
        $this->assertSame(['A-03'], $this->reportReturning($this->dir));
        $this->assertSame(['A-03'], $this->screenReturning());

        $this->mutate('A-03-third.md', 'Статус:       todo', 'Статус:       скасовано');
        $this->assertSame([], $this->reportReturning($this->dir));
        $this->assertSame([], $this->screenReturning());

        $this->mutate('A-03-third.md', 'Статус:       скасовано', 'Статус:       todo');
        $this->mutate('A-03-third.md', 'Залежності:   A-02', 'Залежності:   немає');
        $this->assertSame([], $this->reportReturning($this->dir));
        $this->assertSame([], $this->screenReturning());

        $this->mutate('A-04-fourth.md', 'Вид:          функція', 'Вид:          дефект');
        $this->mutate('A-04-fourth.md', 'Залежності:   немає', 'Залежності:   A-01');
        $this->assertSame(['A-04'], $this->reportReturning($this->dir));
        $this->assertSame(['A-04'], $this->screenReturning());
    }

    public function test_on_the_real_cards_the_screen_and_the_report_name_the_same_returning_cards(): void
    {
        $real = base_path('docs/tasks');
        config(['development.tasks_dir' => $real, 'development.milestones_file' => $real.'/MILESTONES.md']);

        $fromReport = $this->reportReturning($real);
        $this->assertNotEmpty($fromReport, 'no returns on the real cards: the comparison proves nothing');
        $this->assertSame($fromReport, $this->screenReturning());
    }

    public function test_the_waiting_section_comes_first_and_tells_the_three_states_apart(): void
    {
        $this->mutate('A-04-fourth.md', 'Статус:       todo', 'Статус:       review');

        $standing = ProjectStanding::build(TaskCatalogue::build($this->dir, null), $this->milestones);
        $this->assertSame(['A-04'], array_column($standing->waitingReview, 'id'));
        $this->assertSame([], $standing->blocked);
        $this->assertSame(['A-03'], array_column($standing->ready, 'id'));

        $html = $this->html();
        $this->assertLessThan(strpos($html, 'Модулі: оголошений стан'), strpos($html, 'Чекає на людину'));
        $this->assertLessThan(strpos($html, 'Повернення до прийнятої роботи'), strpos($html, 'Модулі: оголошений стан'));
        $this->assertLessThan(strpos($html, 'Усі картки'), strpos($html, 'Повернення до прийнятої роботи'));
    }

    public function test_a_todo_card_with_an_open_dependency_is_blocked_and_names_the_blocker(): void
    {
        $this->mutate('A-02-second.md', 'Статус:       done (частину винесено в A-03)', 'Статус:       todo');

        $standing = ProjectStanding::build(TaskCatalogue::build($this->dir, null), $this->milestones);
        $this->assertSame(['A-03'], array_column($standing->blocked, 'id'));
        $this->assertSame(['A-02'], array_column($standing->blocked[0]['openDependencies'], 'id'));
        $this->assertSame(['A-02', 'A-04'], array_column($standing->ready, 'id'));

        $text = $this->text($this->standing($this->html()));
        $this->assertMatchesRegularExpression('/Заблоковано залежністю \(todo\) 1 .*A-03.*чекає на: A-02 \(todo\)/u', $text);
    }

    public function test_a_card_moves_from_blocked_to_ready_when_its_dependency_closes(): void
    {
        $this->mutate('A-02-second.md', 'Статус:       done (частину винесено в A-03)', 'Статус:       in progress');
        $before = ProjectStanding::build(TaskCatalogue::build($this->dir, null), $this->milestones);
        $this->assertContains('A-03', array_column($before->blocked, 'id'));
        $this->assertNotContains('A-03', array_column($before->ready, 'id'));
        $this->assertMatchesRegularExpression('/Готові до запуску[^<]*<span[^>]*>1<\/span>/u', $this->html());

        $this->mutate('A-02-second.md', 'Статус:       in progress', 'Статус:       done');

        $after = ProjectStanding::build(TaskCatalogue::build($this->dir, null), $this->milestones);
        $this->assertNotContains('A-03', array_column($after->blocked, 'id'));
        $this->assertContains('A-03', array_column($after->ready, 'id'));
        $this->assertMatchesRegularExpression('/Заблоковано залежністю \(todo\)[^<]*<span[^>]*>0<\/span>/u', $this->html());
    }

    public function test_a_cancelled_or_unknown_dependency_does_not_count_as_closed(): void
    {
        $this->mutate('A-04-fourth.md', 'Залежності:   немає', 'Залежності:   A-99');

        $standing = ProjectStanding::build(TaskCatalogue::build($this->dir, null), $this->milestones);
        $this->assertContains('A-04', array_column($standing->blocked, 'id'));
        $this->assertStringContainsString('картки немає', $this->text($this->standing($this->html())));
    }

    public function test_the_standing_sections_keep_the_p81_guarantees(): void
    {
        $owner = User::factory()->fullAccess()->create();
        $this->actingAs($owner)->get('/admin/development')->assertOk();
        $staff = User::factory()->staff()->create();
        $this->actingAs($staff)->get('/admin/development')->assertForbidden();

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs(User::query()->where('id', '>', 0)->first())->get('/admin/development')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $this->html();
        $few = $count();
        $template = file_get_contents($this->dir.'/A-01-base.md');
        for ($i = 10; $i < 60; $i++) {
            file_put_contents($this->dir."/B-{$i}-extra.md", str_replace('A-01', "B-{$i}", $template));
        }
        $this->assertSame($few, $count());

        $this->assertStringNotContainsString('<form', $this->standing($this->html()));
        $this->assertStringNotContainsString('wire:click', $this->standing($this->html()));
    }

    /** @return array<string, string> module name => the text of its row in the modules table */
    private function rows(string $standing): array
    {
        $this->assertSame(1, preg_match('#<section class="dev-standing-modules">.*?</section>#s', $standing, $m));
        preg_match_all('#<tr>\s*<td>\d+</td>\s*<td>(.*?)</td>(.*?)</tr>#s', $m[0], $all, PREG_SET_ORDER);
        $rows = [];
        foreach ($all as $r) {
            $rows[$this->text($r[1])] = $this->text($r[2]);
        }
        $this->assertNotEmpty($rows);

        return $rows;
    }
}
