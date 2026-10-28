<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Docs\TaskDates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-495: the column of what a card cost in test RUNS, beside the one the executor writes
 * about himself. Two different kinds of number, and the screen says which is which.
 *
 * The three things this holds are the three the card forbade doing quietly:
 *  - a card with runs shows their sum and HOW MANY there were, in the one duration format the screen uses;
 *  - a card no run named shows EMPTY, never 0 - nought would claim the runs did not happen, while the
 *    truth is only that none named this card;
 *  - a dates file of the older seven-column shape still reads, because `docs/tasks/DATES.tsv` carries
 *    hundreds of rows written before this column existed.
 */
class TestedColumnTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/dev-tested-'.bin2hex(random_bytes(6));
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

    /** @param array<string, array{0: string, 1: string}> $tested id => [seconds, runs] */
    private function dates(array $tested): void
    {
        $out = '';
        foreach (['A-01', 'A-02', 'A-03', 'A-04'] as $id) {
            $row = [$id, '2026-10-01', '2026-10-02', '3', '1', '1111111', '1111111|1m|porter'];
            if (isset($tested[$id])) {
                $row[] = $tested[$id][0];
                $row[] = $tested[$id][1];
            }
            $out .= implode("\t", $row)."\n";
        }
        file_put_contents($this->dir.'/DATES.tsv', $out);
    }

    private function page(): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())
            ->get('/admin/development?q=A-0') // P-181: a folded section draws no table; a filter opens them all
            ->assertOk()
            ->getContent();
    }

    /**
     * Livewire wraps every @if of a blade in its own markers - <!--[if BLOCK]><![endif]--> - so a cell
     * that reads `<td ...>15 хв 45 с ...` in the template arrives with two comments inside it. They
     * say nothing about what the screen shows, and an assertion written around them would break the
     * next time Livewire changes them, so they come out before anything is asserted.
     */
    private function withoutLivewireMarkers(string $html): string
    {
        return str_replace(['<!--[if BLOCK]><![endif]-->', '<!--[if ENDBLOCK]><![endif]-->'], '', $html);
    }

    public function test_a_card_shows_what_its_runs_cost_and_how_many_there_were(): void
    {
        $this->dates(['A-01' => ['945', '3']]);

        $html = $this->withoutLivewireMarkers($this->page());

        $this->assertStringContainsString('Тести', $html);
        $this->assertStringContainsString(
            '<td data-card-tested="A-01">15 хв 45 с <span class="dev-muted">за 3</span></td>',
            $html,
            'P-495: the sum of the runs, in the screen\'s one duration format, with their number beside it.'
        );
    }

    public function test_a_card_no_run_named_is_empty_and_not_nought(): void
    {
        $this->dates(['A-01' => ['945', '3']]);

        $html = $this->withoutLivewireMarkers($this->page());

        $this->assertStringContainsString(
            '<td data-card-tested="A-02"></td>',
            $html,
            'P-495: a card no run named says nothing. A 0 there would claim the runs did not happen, which is a '
            .'different statement from "we know of none" - and the prefix that joins a run to a card is a convention.'
        );
        $this->assertStringNotContainsString('<td data-card-tested="A-02">0', $html);
    }

    public function test_the_older_seven_column_dates_file_still_reads(): void
    {
        $this->dates([]);

        $dates = TaskDates::fromFile($this->dir.'/DATES.tsv');

        $this->assertSame([], $dates->skippedLines, 'P-495: docs/tasks/DATES.tsv has hundreds of rows written before this column; a reader that refuses them loses every date we have.');
        $this->assertNotNull($dates->rows['A-01']['work'] ?? null);
        $this->assertNull($dates->rows['A-01']['tested'] ?? null);
    }

    public function test_the_two_kinds_of_number_are_told_apart_on_the_screen(): void
    {
        $this->dates(['A-01' => ['945', '3']]);

        $html = $this->withoutLivewireMarkers($this->page());

        $this->assertStringContainsString('(самозвіт)', $html, 'P-495: what the executor says about himself');
        $this->assertStringContainsString('(зміряно)', $html, 'P-495: what the runs cost; a reader must not take one for the other');
    }
}
