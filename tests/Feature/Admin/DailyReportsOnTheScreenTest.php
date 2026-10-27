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

    public function test_the_newest_day_is_shown_whole_with_its_date_and_the_others_are_a_list(): void
    {
        $this->report('2026-10-24', "# 24 жовтня 2026\n\nстарий текст, якого на екрані бути не повинно\n");
        $this->report('2026-10-26', "# 26 жовтня 2026\n\n```\nкоміти             131\n```\n");

        $html = $this->screen();

        $this->assertStringContainsString('Денні звіти', $html);
        $this->assertStringContainsString('data-daily-count>2<', $html);
        $this->assertStringContainsString('data-daily-latest-date>26 жовтня 2026<', $html, 'the day the numbers belong to is on the screen');
        $this->assertStringContainsString('коміти             131', $html, 'and its numbers are there, as the file froze them');
        $this->assertStringContainsString('data-daily-day="2026-10-24"', $html);
        $this->assertStringContainsString('24 жовтня 2026', $html);
        $this->assertStringNotContainsString('старий текст', $html, 'an older day is a date, not a canvas of text');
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
