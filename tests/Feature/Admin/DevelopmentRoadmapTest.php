<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Docs\ProjectStanding;
use App\Support\Docs\TaskCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-215-roadmap-block.md, ADR 0030: the roadmap block of the Розробка screen.
 * The text of the map lives in tests/Fixtures/Docs/milestones-with-roadmap.md (invented, not a
 * copy of the real map); the real MILESTONES.md is read only by the tests that say so.
 *
 * Fixture cards (tests/Fixtures/Docs/valid): A-01 done/процес; A-02 done/прокат; A-03 todo/прокат;
 * A-04 todo/магазин.
 */
class DevelopmentRoadmapTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private string $milestones;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/dev-roadmap-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (glob(__DIR__.'/../../Fixtures/Docs/valid/*.md') as $file) {
            copy($file, $this->dir.'/'.basename($file));
        }
        $this->milestones = $this->dir.'/MILESTONES.md';
        copy(__DIR__.'/../../Fixtures/Docs/milestones-with-roadmap.md', $this->milestones);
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

    private function edit(string $path, string $search, string $replace): void
    {
        $text = file_get_contents($path);
        $this->assertStringContainsString($search, $text, "[{$search}] is not in {$path}");
        file_put_contents($path, str_replace($search, $replace, $text));
    }

    private function page(): string
    {
        $owner = User::factory()->fullAccess()->create();

        return html_entity_decode($this->actingAs($owner)->get('/admin/development')->assertOk()->getContent(), ENT_QUOTES);
    }

    private function block(?string $html = null): string
    {
        $this->assertSame(1, preg_match('#<section class="dev-standing-roadmap">.*?</section>#s', $html ?? $this->page(), $m), 'the roadmap block is missing');

        return $m[0];
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', strip_tags($html)));
    }

    private function standing(): ProjectStanding
    {
        return ProjectStanding::build(TaskCatalogue::build($this->dir, null), $this->milestones);
    }

    public function test_the_steps_are_shown_in_the_order_of_the_file_with_the_state_the_content_and_the_closing(): void
    {
        $text = $this->text($this->block());

        // the body of each step, in the file's order, as one run of text
        $this->assertStringContainsString(
            '1. Alpha зроблено Що в ньому: the first thing Коли закривається: when alpha is verified '
            .'2. Bravo в роботі ми тут Що в ньому: the second thing Коли закривається: when bravo is shipped '
            .'3. Charlie не почато Що в ньому: the third thing Коли закривається: when charlie is shipped',
            $text,
        );
        $this->assertStringNotContainsString('Prose after the roadmap', $text, 'the section ends at the next heading');
    }

    public function test_exactly_one_step_is_marked_here_and_it_is_the_one_the_file_marks(): void
    {
        $block = $this->block();

        $this->assertSame(3, substr_count($block, 'data-road-step'));
        $this->assertSame(1, substr_count($block, 'data-road-here'));
        $this->assertSame(1, preg_match('#<li[^>]*data-road-here[^>]*>(.*?)</li>#s', $block, $m));
        $this->assertStringContainsString('2. Bravo', $this->text($m[1]));
        $this->assertStringContainsString('ми тут', $this->text($m[1]));
        $this->assertSame(1, substr_count($this->text($block), 'ми тут'), 'the marker is drawn once, and the explanation does not repeat it');
    }

    public function test_the_block_stands_below_the_waiting_section_and_above_the_modules(): void
    {
        $html = $this->page();

        $this->assertLessThan(strpos($html, 'Дорожня карта'), strpos($html, 'Чекає на людину'));
        $this->assertLessThan(strpos($html, 'Модулі: оголошений стан'), strpos($html, 'Дорожня карта'));
    }

    public function test_moving_the_state_and_the_marker_in_the_file_moves_them_on_the_screen(): void
    {
        $this->edit($this->milestones, '| 2. **Bravo** | **в роботі** |', '| 2. **Bravo** | **зроблено** |');
        $this->edit($this->milestones, '| **ми тут** |', '| |');
        $this->edit($this->milestones, '| 3. Charlie | не почато | the third thing | when charlie is shipped | |', '| 3. Charlie | в роботі | the third thing | when charlie is shipped | **ми тут** |');

        $text = $this->text($this->block());
        $this->assertStringContainsString('2. Bravo зроблено Що в ньому', $text);
        $this->assertStringNotContainsString('в роботі ми тут Що в ньому: the second', $text);
        $this->assertStringContainsString('3. Charlie в роботі ми тут Що в ньому', $text);
        $this->assertSame(1, substr_count($this->block(), 'data-road-here'));
    }

    public function test_a_missing_section_is_said_in_words_and_does_not_pretend_to_be_zero_steps(): void
    {
        $text = file_get_contents($this->milestones);
        file_put_contents($this->milestones, substr($text, 0, strpos($text, '## Дорожня карта')));

        $block = $this->block();
        $this->assertStringContainsString('немає розділу «Дорожня карта»', $this->text($block));
        $this->assertStringContainsString('Це не означає, що кроків нуль', $this->text($block));
        $this->assertStringNotContainsString('data-road-step', $block);
        // the module list is untouched by the missing section
        $this->assertStringContainsString('Модулі: оголошений стан', $this->page());
        $this->assertStringContainsString('Rental', $this->text($this->page()));
    }

    public function test_a_section_without_a_table_and_a_missing_file_are_each_said_in_words(): void
    {
        $this->edit($this->milestones, '| Крок | Стан |', '| Етап | Стан |');
        $this->assertStringContainsString('не знайдено таблиці кроків', $this->text($this->block()));

        unlink($this->milestones);
        $text = $this->text($this->block());
        $this->assertStringContainsString('MILESTONES.md немає: дорожню карту екрану нізвідки взяти', $text);
        $this->assertStringNotContainsString('data-road-step', $this->block());
    }

    public function test_no_step_marked_or_two_steps_marked_is_reported_not_guessed(): void
    {
        $this->edit($this->milestones, '| **ми тут** |', '| |');
        $this->assertStringContainsString('жоден крок не позначено «ми тут»', $this->text($this->block()));
        $this->assertStringNotContainsString('data-road-here', $this->block());

        $this->edit($this->milestones, '| 1. Alpha | зроблено | the first thing | when alpha is verified | |', '| 1. Alpha | зроблено | the first thing | when alpha is verified | тут |');
        $this->edit($this->milestones, '| 3. Charlie | не почато | the third thing | when charlie is shipped | |', '| 3. Charlie | не почато | the third thing | when charlie is shipped | тут |');
        $block = $this->block();
        $this->assertStringContainsString('на кількох кроках одразу', $this->text($block));
        $this->assertSame(2, substr_count($block, 'data-road-here'));
        $this->assertCount(3, $this->standing()->roadmap, 'the steps are still shown');
    }

    public function test_the_state_of_a_step_is_not_derived_from_cards(): void
    {
        $before = $this->block();

        // every card of the fixture closed, and one more card on the milestone of the "here" step
        foreach (glob($this->dir.'/A-*.md') as $card) {
            file_put_contents($card, preg_replace('/^(Статус:\s+).*$/mu', '$1done', file_get_contents($card)));
        }
        $this->assertSame([], $this->standing()->ready, 'precondition: nothing left to do among the cards');
        $this->assertSame([], $this->standing()->waitingReview);

        $this->assertSame($before, $this->block());

        // and the other way: reopening the cards changes nothing either
        foreach (glob($this->dir.'/A-*.md') as $card) {
            file_put_contents($card, preg_replace('/^(Статус:\s+).*$/mu', '$1todo', file_get_contents($card)));
        }
        $this->assertSame($before, $this->block());
    }

    public function test_the_block_holds_no_percent_and_no_sum_over_the_steps(): void
    {
        $text = $this->text($this->block());

        $this->assertDoesNotMatchRegularExpression('/\d\s*%/', $text);
        $this->assertDoesNotMatchRegularExpression('/\d+\s*(з|із|of)\s*\d+/u', $text);
        $this->assertDoesNotMatchRegularExpression('/(готовн|загальн|усього кроків|пройдено)/ui', $text);
        $members = array_map(fn ($p) => $p->getName(), (new \ReflectionClass(ProjectStanding::class))->getProperties());
        foreach ($members as $name) {
            $this->assertDoesNotMatchRegularExpression('/percent|total|overall|progress|done_steps|stepsDone/i', $name);
        }
    }

    public function test_a_decoy_table_outside_the_modules_section_adds_no_module(): void
    {
        $before = array_column($this->standing()->modules, 'name');
        $this->assertSame(['Process', 'Rental', 'Store'], $before);

        // four cells and a digit first: exactly what the old reader took for a module
        file_put_contents($this->milestones, "\n## Decoy\n\n| 1 | Decoy module | так | `x` |\n", FILE_APPEND);
        $this->assertSame($before, array_column($this->standing()->modules, 'name'));

        // the same row inside the roadmap section, and in a section above the modules table
        $this->edit($this->milestones, "### Нотатка\n", "| 7 | Decoy in roadmap | так | `x` |\n\n### Нотатка\n");
        $this->edit($this->milestones, "# Modules of the fixture project\n", "# Modules of the fixture project\n\n## Before\n\n| 9 | Decoy before | так | `x` |\n\n## Real\n");
        $this->assertSame($before, array_column($this->standing()->modules, 'name'));
        $this->assertStringNotContainsString('Decoy', $this->text($this->page()));
        // and the roadmap does not take the module rows either
        $this->assertCount(3, $this->standing()->roadmap);
    }

    public function test_the_module_table_still_works_when_it_sits_under_its_own_heading(): void
    {
        $this->edit($this->milestones, "# Modules of the fixture project\n", "# Modules of the fixture project\n\n## Real\n");

        $this->assertSame(['Process', 'Rental', 'Store'], array_column($this->standing()->modules, 'name'));
    }

    public function test_on_the_real_file_every_row_of_its_roadmap_is_a_step_and_exactly_one_is_here(): void
    {
        $real = base_path('docs/tasks/MILESTONES.md');
        config(['development.tasks_dir' => base_path('docs/tasks'), 'development.milestones_file' => $real]);

        // counted without the parser under test: rows after the heading whose first cell is "N. "
        $lines = preg_split('/\r\n|\n/', file_get_contents($real));
        $start = array_search('## Дорожня карта', $lines, true);
        $this->assertIsInt($start, 'the real file has the roadmap section');
        $rows = $here = 0;
        for ($i = $start + 1; $i < count($lines) && ! preg_match('/^#{1,6}\s/', $lines[$i]); $i++) {
            if (preg_match('/^\|\s*\d+\.\s/', $lines[$i])) {
                $rows++;
                $cells = explode('|', rtrim($lines[$i]));
                $here += trim(str_replace('*', '', $cells[count($cells) - 2])) !== '' ? 1 : 0;
            }
        }
        $this->assertGreaterThan(0, $rows);
        $this->assertSame(1, $here);

        $block = $this->block();
        $this->assertSame($rows, substr_count($block, 'data-road-step'));
        $this->assertSame(1, substr_count($block, 'data-road-here'));
        $this->assertSame(count(array_filter(array_column($this->standing()->modules, 'name'))), count($this->standing()->modules));
    }

    public function test_only_the_owner_sees_the_block(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/development')->assertForbidden();
    }

    public function test_the_block_costs_no_query_of_its_own(): void
    {
        $with = $this->measure();
        file_put_contents($this->milestones, substr(file_get_contents($this->milestones), 0, strpos(file_get_contents($this->milestones), '## Дорожня карта')));
        $without = $this->measure();

        $this->assertSame($without, $with);
    }

    private function measure(): int
    {
        $owner = User::factory()->fullAccess()->create();
        $this->actingAs($owner)->get('/admin/development')->assertOk(); // warm-up: the first render measures the panel booting
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($owner)->get('/admin/development')->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();
        fwrite(STDERR, "\nQUERIES={$n}\n");

        return $n;
    }
}
