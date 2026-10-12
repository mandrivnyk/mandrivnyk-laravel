<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Docs\ProjectStanding;
use App\Support\Docs\TaskCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-233-the-screen-explains-itself.md: the returns block says what it means, and
 * the subsection "Де ми насправді" is shown from MILESTONES.md. The wording of the returns
 * block is the card's own and is pinned to the body of the page (P-211), not to a heading.
 * The subsection of the fixture is invented; the real MILESTONES.md is read only by the test
 * that says so, and its text is not copied here.
 */
class DevelopmentExplainsItselfTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private string $milestones;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/dev-explains-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (glob(__DIR__.'/../../Fixtures/Docs/valid/*.md') as $file) {
            copy($file, $this->dir.'/'.basename($file));
        }
        $this->milestones = $this->dir.'/MILESTONES.md';
        copy(__DIR__.'/../../Fixtures/Docs/milestones-with-roadmap.md', $this->milestones);
        file_put_contents($this->milestones, "\n### Де ми насправді\n\nFirst line of the standing\nsecond line of the same paragraph.\n\n| | then | now |\n|---|---|---|\n| widgets | 1 | **7** |\n\nClosing words after the table.\n", FILE_APPEND);
        config([
            'development.tasks_dir' => $this->dir,
            'development.dates_file' => $this->dir.'/DATES.tsv',
            'development.milestones_file' => $this->milestones,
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

    private function edit(string $search, string $replace): void
    {
        $text = file_get_contents($this->milestones);
        $this->assertStringContainsString($search, $text);
        file_put_contents($this->milestones, str_replace($search, $replace, $text));
    }

    private function page(): string
    {
        $owner = User::factory()->fullAccess()->create();

        return html_entity_decode($this->actingAs($owner)->get('/admin/development')->assertOk()->getContent(), ENT_QUOTES);
    }

    private function section(string $class, ?string $html = null): string
    {
        $this->assertSame(1, preg_match('#<section class="'.$class.'">.*?</section>#s', $html ?? $this->page(), $m), "{$class} is missing");

        return $m[0];
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('><', '> <', $html))));
    }

    public function test_the_returns_block_says_what_it_means_in_the_words_of_the_card(): void
    {
        $text = $this->text($this->section('dev-standing-returns'));

        $this->assertStringContainsString(
            'Скільки разів ми поверталися до вже прийнятого '
            .'Коли картка виду «доведення» або «дефект» посилається в «Залежності» на іншу картку — ми повернулися до роботи, яку вже приймали: '
            .'або довести те, що лишилося без сторожа, або полагодити те, що зламалося. '
            .'Наприклад, P-205 («сума не відʼємна») повернулася до P-199 і P-204, а з приймання самої P-205 вийшла P-211. '
            .'Це число відповідає не на питання «скільки зроблено», а на питання «як іде робота». '
            .'Там, де повернень багато, робота крутиться на місці — і це варто бачити поруч із будь-яким числом про зроблене. '
            .'Порівнюємо з картками тієї самої віхи, які щось будували: без виду «процес» (він обслуговує решту) і без скасованих (вони не робота).',
            $text,
        );
        // the mechanics stay, and after the meaning, not instead of it
        $this->assertGreaterThan(strpos($text, 'Порівнюємо з картками'), strpos($text, 'Як відібрано'));
    }

    public function test_the_caption_of_the_number_reads_as_a_sentence(): void
    {
        // fixture: прокат has A-02 done and A-03 todo, both of kind other than процес
        $text = $this->text($this->section('dev-standing-returns'));

        $this->assertStringContainsString('з 2 карток цієї віхи, що щось будували', $text);
        $this->assertStringNotContainsString('що не «процес» і не скасовані:', $text);
    }

    public function test_the_standing_is_shown_under_the_roadmap_from_the_file(): void
    {
        $html = $this->page();
        $text = $this->text($this->section('dev-standing-where', $html));

        $this->assertStringContainsString('Де ми насправді First line of the standing second line of the same paragraph.', $text);
        $this->assertStringContainsString('then now widgets 1 7', $text);
        $this->assertStringContainsString('Closing words after the table.', $text);
        $this->assertGreaterThan(strpos($html, 'dev-standing-roadmap'), strpos($html, 'dev-standing-where'));
        $this->assertLessThan(strpos($html, 'dev-standing-modules'), strpos($html, 'dev-standing-where'));
    }

    public function test_changing_the_subsection_in_the_file_changes_the_screen(): void
    {
        $this->edit('| widgets | 1 | **7** |', '| widgets | 1 | **8** |');
        $this->edit('Closing words after the table.', 'Other closing words.');

        $text = $this->text($this->section('dev-standing-where'));
        $this->assertStringContainsString('widgets 1 8', $text);
        $this->assertStringContainsString('Other closing words.', $text);
        $this->assertStringNotContainsString('Closing words after', $text);
    }

    public function test_a_missing_subsection_a_missing_roadmap_and_a_missing_file_are_each_said_in_words(): void
    {
        $this->edit('### Де ми насправді', '### Something else');
        $text = $this->text($this->section('dev-standing-where'));
        $this->assertStringContainsString('немає підрозділу «Де ми насправді»', $text);
        $this->assertStringNotContainsString('First line of the standing', $text);

        $this->edit('## Дорожня карта', '## Інше');
        $this->assertStringContainsString('немає розділу «Дорожня карта»', $this->text($this->section('dev-standing-where')));

        unlink($this->milestones);
        $this->assertStringContainsString('MILESTONES.md немає', $this->text($this->section('dev-standing-where')));
    }

    public function test_a_subsection_outside_the_roadmap_is_not_the_standing(): void
    {
        $text = file_get_contents($this->milestones);
        file_put_contents($this->milestones, str_replace('## Дорожня карта', "## Раніше\n\n### Де ми насправді\n\nWrong place.\n\n## Дорожня карта", $text));
        // the subsection inside the roadmap is still the one shown
        $shown = $this->text($this->section('dev-standing-where'));
        $this->assertStringContainsString('First line of the standing', $shown);
        $this->assertStringNotContainsString('Wrong place.', $shown);

        // a sibling section after the roadmap is not inside it either
        $this->edit("\n### Де ми насправді\n\nFirst line", "\n## Де ми насправді\n\nFirst line");
        $this->assertStringContainsString('немає підрозділу «Де ми насправді»', $this->text($this->section('dev-standing-where')));
    }

    public function test_the_subsection_never_reaches_the_steps_and_the_steps_never_the_subsection(): void
    {
        // a table with the very header of the roadmap, inside the subsection
        file_put_contents($this->milestones, "\n| Крок | Стан | Що в ньому | Коли закривається | Де ми |\n|---|---|---|---|---|\n| 9. Decoy | x | y | z | **ми тут** |\n", FILE_APPEND);
        $standing = ProjectStanding::build(TaskCatalogue::build($this->dir, null), $this->milestones);

        $this->assertCount(3, $standing->roadmap);
        $this->assertSame(['1. Alpha', '2. Bravo', '3. Charlie'], array_column($standing->roadmap, 'step'));
        $roadmap = $this->text($this->section('dev-standing-roadmap'));
        $this->assertStringNotContainsString('widgets', $roadmap);
        $this->assertStringNotContainsString('Decoy', $roadmap);
        $this->assertStringNotContainsString('Alpha', $this->text($this->section('dev-standing-where')));
        $this->assertSame(['Process', 'Rental', 'Store'], array_column($standing->modules, 'name'));
    }

    public function test_on_the_real_file_the_screen_shows_what_the_file_holds_under_the_heading(): void
    {
        $real = base_path('docs/tasks/MILESTONES.md');
        config(['development.tasks_dir' => base_path('docs/tasks'), 'development.milestones_file' => $real]);

        // counted without the parser under test
        $lines = preg_split('/\r\n|\n/', file_get_contents($real));
        $start = array_search('### Де ми насправді', $lines, true);
        $this->assertIsInt($start, 'the real file has the subsection');
        $rows = 0;
        $words = [];
        for ($i = $start + 1; $i < count($lines) && ! preg_match('/^#{1,6}\s/', $lines[$i]); $i++) {
            if (preg_match('/^\|\s*---/', $lines[$i])) {
                continue;
            }
            if (str_starts_with($lines[$i], '|')) {
                $rows++;
            } elseif (trim($lines[$i]) !== '') {
                $words[] = trim(str_replace(['*', '`'], '', $lines[$i]));
            }
        }
        $this->assertGreaterThan(0, $rows);
        $this->assertNotEmpty($words);

        $html = $this->section('dev-standing-where');
        $this->assertSame($rows, substr_count($html, '<tr>'));
        $text = $this->text($html);
        foreach ($words as $line) {
            $this->assertStringContainsString($line, $text, 'a line of the subsection is missing on the screen');
        }
    }

    public function test_bold_in_the_file_is_bold_on_the_screen_as_markup(): void
    {
        file_put_contents($this->milestones, "\nA paragraph with **3 803** in it and `code`.\n", FILE_APPEND);
        $raw = $this->actingAs(User::factory()->fullAccess()->create())->get('/admin/development')->assertOk()->getContent();
        preg_match('#<section class="dev-standing-where">.*?</section>#s', $raw, $m);

        $this->assertStringContainsString('<td><strong>7</strong></td>', $m[0]);
        $this->assertStringContainsString('<strong>3 803</strong>', $m[0]);
        $this->assertStringNotContainsString('*', $m[0]);
    }

    public function test_bold_never_opens_the_way_to_other_markup(): void
    {
        file_put_contents($this->milestones, "\nHostile **<script>alert(1)</script>** and <b>plain</b>.\n", FILE_APPEND);
        $raw = $this->actingAs(User::factory()->fullAccess()->create())->get('/admin/development')->assertOk()->getContent();
        preg_match('#<section class="dev-standing-where">.*?</section>#s', $raw, $m);

        $this->assertStringNotContainsString('<script>alert', $m[0]);
        $this->assertStringNotContainsString('<b>plain', $m[0]);
        $this->assertStringContainsString('<strong>&lt;script&gt;alert(1)&lt;/script&gt;</strong>', $m[0]);
    }

    public function test_the_header_of_the_table_has_no_empty_cell(): void
    {
        $html = preg_replace('/<!--.*?-->/s', '', $this->section('dev-standing-where'));

        $this->assertSame(0, preg_match('#<th>\s*</th>#', $html));
        $this->assertStringContainsString('<th>Показник</th>', $html);

        $this->edit('| | then | now |', '| Thing | then | now |');
        $this->assertStringContainsString('<th>Thing</th>', preg_replace('/<!--.*?-->/s', '', $this->section('dev-standing-where')));
    }

    public function test_on_the_real_file_every_bold_pair_of_the_subsection_is_a_tag_and_the_other_tables_stay_clean(): void
    {
        $real = base_path('docs/tasks/MILESTONES.md');
        config(['development.tasks_dir' => base_path('docs/tasks'), 'development.milestones_file' => $real]);

        $lines = preg_split('/\r\n|\n/', file_get_contents($real));
        $start = array_search('### Де ми насправді', $lines, true);
        $pairs = 0;
        for ($i = $start + 1; $i < count($lines) && ! preg_match('/^#{1,6}\s/', $lines[$i]); $i++) {
            $pairs += preg_match_all('/\*\*.+?\*\*/u', $lines[$i]);
        }
        $this->assertGreaterThan(0, $pairs);
        $this->assertSame($pairs, substr_count($this->section('dev-standing-where'), '<strong>'));

        $standing = ProjectStanding::build(TaskCatalogue::build(base_path('docs/tasks'), null), $real);
        foreach ([...$standing->modules, ...$standing->roadmap] as $row) {
            foreach (array_filter($row, 'is_string') as $value) {
                $this->assertStringNotContainsString('*', $value);
                $this->assertStringNotContainsString('`', $value);
            }
        }
    }

    public function test_the_screen_costs_the_same_queries_as_before(): void
    {
        $with = $this->measure();
        file_put_contents($this->milestones, substr(file_get_contents($this->milestones), 0, strpos(file_get_contents($this->milestones), '### Де ми насправді')));
        $this->assertSame($with, $this->measure());
    }

    private function measure(): int
    {
        $owner = User::factory()->fullAccess()->create();
        $this->actingAs($owner)->get('/admin/development')->assertOk(); // warm-up
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($owner)->get('/admin/development')->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();
        fwrite(STDERR, "\nQUERIES={$n}\n");

        return $n;
    }
}
