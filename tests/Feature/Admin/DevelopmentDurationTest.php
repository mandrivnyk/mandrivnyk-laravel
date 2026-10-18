<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Docs\TaskDurationReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-355-how-long-the-executor-worked.md. Fixture milestones: A-01 "процес",
 * A-02 and A-03 "прокат", A-04 "магазин". The dates file carries the trailers column:
 * A-01 one run, A-02 two runs (2m58s + 16m47s = 19m45s, the P-107 case), A-03 a broken
 * duration, A-04 a signed run without a duration next to a good one.
 */
class DevelopmentDurationTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/dev-duration-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (glob(__DIR__.'/../../Fixtures/Docs/valid/*.md') as $file) {
            copy($file, $this->dir.'/'.basename($file));
        }
        config(['development.tasks_dir' => $this->dir, 'development.dates_file' => $this->dir.'/DATES.tsv']);
        $this->dates([
            'A-01' => '1111111|1m|porter',
            'A-02' => '2222222|2m58s|porter;3333333|16m47s|porter',
            'A-03' => '4444444|abc|porter',
            'A-04' => '5555555|5m|porter;6666666||',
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

    /** @param  array<string, string>  $trailers */
    private function dates(array $trailers): void
    {
        $out = '';
        foreach ($trailers as $id => $field) {
            $hashes = implode(',', array_map(fn ($e) => explode('|', $e)[0], explode(';', $field)));
            $out .= implode("\t", [$id, '2026-10-01', '2026-10-02', '3', substr_count($field, ';') + 1, $hashes, $field])."\n";
        }
        file_put_contents($this->dir.'/DATES.tsv', $out);
    }

    private function page(): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())
            ->get('/admin/development?open[]=процес&open[]=прокат&open[]=магазин')->assertOk()->getContent();
    }

    private function cell(string $html, string $id): string
    {
        preg_match('/<td data-card-duration="'.$id.'">(.*?)<\/td>/su', $html, $m);

        return trim(strip_tags($m[1] ?? 'NO CELL'));
    }

    private function footer(string $html, string $key): string
    {
        preg_match('/<tr data-section-duration="'.$key.'">.*?<\/td>\s*<td>(.*?)<\/td>/su', $html, $m);

        return trim(preg_replace('/\s+/u', ' ', strip_tags($m[1] ?? 'NO FOOTER')));
    }

    public function test_a_card_shows_the_sum_of_all_its_runs_in_the_report_format(): void
    {
        $html = $this->page();

        $this->assertSame(TaskDurationReport::human(178 + 1007), '19 хв 45 с');
        $this->assertSame('19 хв 45 с', $this->cell($html, 'A-02'));
        $this->assertSame(TaskDurationReport::human(60), $this->cell($html, 'A-01'));
        $this->assertSame('1 хв', $this->cell($html, 'A-01'));
    }

    public function test_no_trailer_or_a_broken_one_is_empty_and_never_zero(): void
    {
        $html = $this->page();

        $this->assertSame('', $this->cell($html, 'A-03'));

        unlink($this->dir.'/DATES.tsv');
        $html = $this->page();
        foreach (['A-01', 'A-02', 'A-03', 'A-04'] as $id) {
            $this->assertSame('', $this->cell($html, $id), "{$id} has no dates file, so no duration");
        }
        $this->assertSame('немає даних · по 0 із 2 карток розділу', $this->footer($html, 'прокат'));
    }

    public function test_a_broken_trailer_does_not_take_the_page_or_the_other_cards_down(): void
    {
        $html = $this->page();

        $this->assertSame('', $this->cell($html, 'A-03'));
        $this->assertSame('19 хв 45 с', $this->cell($html, 'A-02'));
        $this->assertSame('1 хв', $this->cell($html, 'A-01'));
    }

    public function test_a_card_with_a_signed_run_without_a_duration_is_marked_partial(): void
    {
        $html = $this->page();

        $this->assertSame('5 хв не всі прогони', preg_replace('/\s+/u', ' ', $this->cell($html, 'A-04')));
    }

    public function test_the_footer_carries_the_sum_and_the_coverage(): void
    {
        $html = $this->page();

        $this->assertSame('19 хв 45 с · по 1 із 2 карток розділу', $this->footer($html, 'прокат'));
        $this->assertSame('1 хв · по 1 із 1 карток розділу', $this->footer($html, 'процес'));
        $this->assertSame('5 хв · по 1 із 1 карток розділу', $this->footer($html, 'магазин'));
    }

    public function test_the_self_report_is_signed_on_the_screen(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('Тривалість <span class="dev-muted">(самозвіт)</span>', $html);
        $this->assertStringContainsString('самозвіт виконавців з трейлерів комітів, не вимір і не вік картки', $html);
    }

    public function test_a_folded_section_draws_no_duration(): void
    {
        $html = $this->actingAs(User::factory()->fullAccess()->create())->get('/admin/development')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-card-duration', $html);
        $this->assertStringNotContainsString('data-section-duration', $html);
    }

    public function test_opening_the_screen_writes_nothing_to_the_database(): void
    {
        $user = User::factory()->fullAccess()->create();
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        $this->actingAs($user)->get('/admin/development?open[]=прокат')->assertOk();

        $this->assertSame([], array_values(array_filter($writes, fn ($s) => ! str_contains($s, 'sessions'))));
    }
}
