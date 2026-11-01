<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P-510: the «Денні звіти» section of the Розробка screen. It READS the files and recomputes nothing
 * (ADR 0030 §1): a report's numbers describe THAT day and are frozen in it, so the date is their
 * signature (§3). The newest day is shown whole; the rest are a list of dates, because thirty-five days
 * of full text would make the screen unusable.
 */
class DailyReportsOnTheScreenTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/daily-screen-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        config(['development.daily_dir' => $this->dir]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function report(string $date, string $body): void
    {
        file_put_contents($this->dir.'/'.$date.'.md', $body);
    }

    private function screen(): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())->get('/admin/development')->assertOk()->getContent();
    }

    /**
     * P-585 (owner, 01.11) turned this round: EVERY day opens where it stands, and all of them start closed.
     * Until then only the newest was printed and an older day was a bare date - «an older day is a date, not a
     * canvas of text» is what this test used to hold, and the screen was unusable the moment you wanted
     * yesterday. What stays from that rule is the SHAPE: the page opens as a list of dates, and a day's text is
     * behind its own `details`, so nothing is spread over the screen until someone asks for it.
     */
    public function test_every_day_is_an_accordion_of_its_own_and_all_of_them_start_closed(): void
    {
        $this->report('2026-10-24', "# 24 жовтня 2026\n\nстарий текст, який тепер за клацанням\n");
        $this->report('2026-10-26', "# 26 жовтня 2026\n\n```\nкоміти             131\n```\n");

        $html = $this->screen();

        $this->assertStringContainsString('Денні звіти', $html);
        $this->assertStringContainsString('data-daily-count>2<', $html);
        $this->assertStringContainsString('data-daily-latest-date>26 жовтня 2026<', $html, 'the day the numbers belong to is on the screen');
        $this->assertStringContainsString('коміти             131', $html, 'and its numbers are there, as the file froze them');
        $this->assertStringContainsString('data-daily-day="2026-10-24"', $html);
        $this->assertStringContainsString('24 жовтня 2026', $html);
        $this->assertStringContainsString('старий текст, який тепер за клацанням', $html, 'an older day is readable now - it was not');

        // Two days, two accordions, and not one of them open: `<details ... open>` appears nowhere among them.
        $this->assertSame(2, substr_count($html, 'data-daily-details'));
        $this->assertSame(0, preg_match_all('~<details[^>]*data-daily-details[^>]*\sopen~', $html), 'every day starts closed (owner, 01.11)');
        $this->assertSame(2, preg_match_all('~<summary class="dev-toggle"[^>]*>\d+ \p{L}+ 2026</summary>~u', $html), 'each date is the switch of its own day');
    }

    /** The list as a whole folds too, and it is the same native mechanism - no script on this screen (P-81). */
    public function test_the_whole_list_folds_with_one_switch(): void
    {
        $this->report('2026-10-26', "# 26 жовтня 2026\n\nтекст\n");

        $html = $this->screen();

        $this->assertMatchesRegularExpression('~<details class="dev-daily-all" data-daily-all open>~', $html, 'the list itself is open: it is a list of dates, which is what the section is for');
        $this->assertStringContainsString('data-daily-all-toggle', $html);

        // P-81 keeps Alpine state out of THIS view - the panel around it is Filament's and is full of it, so the
        // claim is about the section's own markup, read from the file.
        $view = (string) file_get_contents(resource_path('views/filament/pages/development.blade.php'));
        $this->assertSame(1, preg_match('~<section class="dev-standing-suite" data-daily-reports>.*?</section>~s', $view, $block));
        $this->assertStringNotContainsString('x-data', $block[0], 'the fold is the browser\'s own, not Alpine');
        $this->assertStringNotContainsString('wire:', $block[0], 'nor a round trip to the server');
    }

    public function test_the_screen_reads_the_file_rather_than_keeping_a_copy(): void
    {
        $this->report('2026-10-26', "# 26 жовтня 2026\n\nкоміти 131\n");
        $this->assertStringContainsString('коміти 131', $this->screen());

        $this->report('2026-10-26', "# 26 жовтня 2026\n\nкоміти 132\n");
        $html = $this->screen();

        $this->assertStringContainsString('коміти 132', $html, 'the file changed and so did the screen');
        $this->assertStringNotContainsString('коміти 131', $html);
    }

    public function test_with_no_reports_the_screen_says_how_they_are_made(): void
    {
        $html = $this->screen();

        $this->assertStringContainsString('Денні звіти', $html);
        $this->assertStringContainsString('docs:day --backfill', $html, 'an empty section names the instrument, not a zero');
    }
}
