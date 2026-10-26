<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Project\NewProjectGuide;
use App\Support\Project\SuiteOptimisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P-501: the chapter on the Розробка screen about what the suite cost and what was done about it,
 * and the same thing carried into the instruction for a new project.
 *
 * This block is the ONE place on that screen where numbers are typed instead of read, and the
 * reason is in SuiteOptimisation's docblock: a run that happened once cannot be re-read. The price
 * of typing them is that they can drift from the prose around them, so this test holds the two
 * together: every figure the page prints must come from the class, and the arithmetic of the
 * summary must follow from the stages rather than be stated beside them.
 */
class SuiteOptimisationTest extends TestCase
{
    use RefreshDatabase;

    private function page(): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())
            ->get('/admin/development')
            ->assertOk()
            ->getContent();
    }

    private function block(): string
    {
        $blade = (string) file_get_contents(resource_path('views/filament/pages/development.blade.php'));
        $start = strpos($blade, 'data-suite-optimisation');
        $this->assertNotFalse($start);

        return substr($blade, $start, (int) strpos($blade, '</section>', $start) - $start);
    }

    public function test_the_screen_tells_the_whole_story_stage_by_stage(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('Ціна повної збірки: що з нею робили', $html);
        $this->assertStringContainsString(SuiteOptimisation::MEASURED, $html, 'P-501: a typed measurement without its date is a number nobody can check.');

        foreach (SuiteOptimisation::stages() as $stage) {
            $this->assertStringContainsString($stage['title'], $html);
            $this->assertStringContainsString($stage['problem'], $html, 'P-501: a stage without what was wrong is a changelog line, not an explanation.');
            $this->assertStringContainsString($stage['done'], $html);
            $this->assertStringContainsString($stage['proof'], $html, 'P-501: every stage names what proves it.');
            $this->assertStringContainsString('data-suite-stage="'.$stage['card'].'"', $html);
        }

        foreach (SuiteOptimisation::byTheWay() as $aside) {
            $this->assertStringContainsString('data-suite-aside-card="'.$aside['card'].'"', $html);
        }
    }

    public function test_the_story_starts_where_the_run_log_does(): void
    {
        $html = $this->page();

        $this->assertStringContainsString(SuiteOptimisation::ORIGIN_DATE, $html, 'P-501: the beginning has to be dated, or it is a memory rather than a record.');
        $this->assertStringContainsString((string) SuiteOptimisation::ORIGIN_TESTS, $html);
        $this->assertStringContainsString((string) SuiteOptimisation::ORIGIN_SECONDS, $html);
        $this->assertGreaterThan(
            SuiteOptimisation::ORIGIN_TESTS,
            SuiteOptimisation::TESTS_NOW,
            'P-501: the seconds of then and of now are only comparable beside their test counts.'
        );

        foreach (SuiteOptimisation::earlier() as $step) {
            $this->assertStringContainsString($step['title'], $html);
            $this->assertStringContainsString($step['text'], $html);
            $this->assertStringContainsString('data-suite-earlier-card="'.$step['card'].'"', $html);
        }
    }

    public function test_the_summary_follows_from_the_stages_rather_than_standing_beside_them(): void
    {
        $stages = SuiteOptimisation::stages();

        $this->assertSame($stages[0]['before'], SuiteOptimisation::before());
        $this->assertSame($stages[array_key_last($stages)]['after'], SuiteOptimisation::after());

        // every stage starts where the one before it ended: a gap would mean a figure nobody measured
        foreach (array_slice($stages, 1) as $i => $stage) {
            $this->assertSame(
                $stages[$i]['after'],
                $stage['before'],
                'P-501: stage "'.$stage['title'].'" starts at a number the stage before it did not end on.'
            );
        }

        $html = $this->page();
        $this->assertStringContainsString(SuiteOptimisation::before().' с', $html);
        $this->assertStringContainsString(SuiteOptimisation::after().' с', $html);
        $this->assertStringContainsString('на '.SuiteOptimisation::saved().' секунд коротше', $html);
        $this->assertSame(SuiteOptimisation::before() - SuiteOptimisation::after(), SuiteOptimisation::saved());
    }

    public function test_the_chapter_says_no_percent_in_the_screens_own_voice(): void
    {
        $block = $this->block();

        $this->assertDoesNotMatchRegularExpression(
            '/\\d\\s*%/u',
            strip_tags($block),
            'P-501: DevelopmentStandingTest forbids a percent in this screen\'s own voice - only a card\'s text may carry one, '
            .'so that the board never drifts into saying how done the project is. Say the seconds instead.'
        );
    }

    public function test_the_template_types_none_of_it_itself(): void
    {
        $block = $this->block();

        foreach (SuiteOptimisation::stages() as $stage) {
            foreach ([$stage['before'], $stage['after']] as $second) {
                $this->assertStringNotContainsString(
                    '>'.$second.' с',
                    $block,
                    'P-501: a second typed into the template drifts from the class and nobody sees it. Print it from SuiteOptimisation.'
                );
            }
        }
    }

    public function test_the_instruction_for_a_new_project_carries_it_too(): void
    {
        $text = (new NewProjectGuide)->text();
        $this->assertNotNull($text, 'P-501: without the document there is nothing to carry the chapter.');

        $this->assertStringContainsString('Швидкість збірки', $text);
        foreach (['воркер', 'схеми', 'прибирання', 'журнал'] as $word) {
            $this->assertStringContainsString($word, $text, 'P-501: the instruction must name "'.$word.'" - that is what a new project is meant to take on day one.');
        }
        $this->assertStringContainsString('schema:dump', $text, 'P-501: the trap that silently destroys non-ASCII has to be named where a new project will read it.');
        $this->assertStringContainsString('--functional', $text, 'P-501: what was measured and REJECTED belongs there too, or it gets tried again.');
    }
}
