<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Docs\ProjectStanding;
use App\Support\Docs\TaskCatalogue;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P-263, reopened: the owner could not read the rows because the "what remains" summary was a third flex
 * neighbour of the card ID and title, and stretched to 1428px beside a 38px ID.
 *
 * There is no browser test in this project, so neither "below the title" nor "no wider than N" is measured
 * here. They are proved by what they stand on: the summary is a sibling BLOCK after the row (so it starts a
 * new line by construction), and its width is a number in the CSS that this file pins. What the rendered
 * width actually is stays unproved without a browser.
 */
class DevelopmentReviewRowLayoutTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/dev-row-'.bin2hex(random_bytes(6));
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

    private function remainsCards(): void
    {
        $heading = '## Перевірка в браузері, 2026-10-13 (сесія на ПК)';
        $this->review('A-01-base.md', '');
        $this->review('A-02-second.md', $heading."\n\nПодивився.\n\n**Власникові не лишається нічого.**\n");
        $this->review('A-03-third.md', $heading."\n\nПодивився.\n\n**Лишається власникові:** вигляд кнопки на\nвузькому екрані.\n");
        $this->review('A-04-fourth.md', $heading."\n\nПодивився.\n\n**Лишається власникові:** колір рамки.\n");
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($doc);
    }

    private function page(): DOMXPath
    {
        return $this->xpath($this->actingAs(User::factory()->fullAccess()->create())
            ->get('/admin/development')->assertOk()->getContent());
    }

    private function css(): string
    {
        return (string) file_get_contents(base_path('resources/css/filament/development.css'));
    }

    private function ruleBody(string $selector): string
    {
        $this->assertSame(1, preg_match('/^'.preg_quote($selector, '/').'\s*\{([^}]*)\}/m', $this->css(), $m), "no rule {$selector}");

        return $m[1];
    }

    public function test_the_summary_is_not_inside_the_flex_row_but_a_direct_child_of_the_card_item(): void
    {
        $this->remainsCards();
        $x = $this->page();

        $this->assertSame(0, $x->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' dev-review ')]//*[@data-review-remains]")->length, 'the summary is still inside the row');
        $this->assertSame(2, $x->query('//li[@data-review-card]/*[@data-review-remains]')->length, 'each remains card has its summary as a direct child of its li');
        $this->assertSame(2, $x->query('//*[@data-review-remains]')->length);
        $this->assertSame(0, $x->query('//li[@data-review-card="A-02" or @data-review-card="A-01"]//*[@data-review-remains]')->length);
    }

    public function test_on_the_real_cards_every_summary_stands_after_its_row_and_none_inside_it(): void
    {
        config(['development.tasks_dir' => base_path('docs/tasks')]);
        $remains = count(ProjectStanding::build(TaskCatalogue::build(base_path('docs/tasks'), null), null)->reviewSplit['remains']);
        $x = $this->page();

        $this->assertSame(0, $x->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' dev-review ')]//*[@data-review-remains]")->length);
        $this->assertSame($remains, $x->query('//li[@data-review-card]/*[@data-review-remains]')->length);
        $this->assertSame($remains, $x->query('//li[@data-review-card]/div[contains(@class,"dev-review")]/following-sibling::*[@data-review-remains]')->length);
    }

    public function test_the_summary_width_is_capped_at_48rem(): void
    {
        $this->assertMatchesRegularExpression('/max-width:\s*48rem;/', $this->ruleBody('.dev-review-remains'));
    }

    public function test_the_cap_wraps_the_text_and_never_cuts_it(): void
    {
        $body = $this->ruleBody('.dev-review-remains');
        foreach (['ellipsis', 'line-clamp', 'overflow', 'white-space', 'display'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body, "the summary rule must not use {$forbidden}");
        }
    }

    public function test_the_summary_is_not_hidden_under_a_details_element(): void
    {
        $this->remainsCards();

        $this->assertSame(0, $this->page()->query('//details//*[@data-review-remains]')->length);
    }
}
