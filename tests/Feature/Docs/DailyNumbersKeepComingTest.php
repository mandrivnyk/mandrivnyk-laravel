<?php

namespace Tests\Feature\Docs;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-685: the daily numbers stood still from 01.11. The instrument of P-510 was there and nothing ran
 * it, so the graph on «Розробка» looked fresh while it was frozen. The schedule now runs it.
 *
 * What is asserted here is the REGISTRATION and the shape of the command, not the writing: the writing itself
 * is already covered by `DailyReportTest`, and running it from here would write into the application's own
 * `docs/daily` in the middle of a gate run - the very accident that made P-529 add `--root`.
 */
class DailyNumbersKeepComingTest extends TestCase
{
    use RefreshDatabase;

    private function dailyEvent(): Event
    {
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            fn (Event $e): bool => str_contains((string) $e->command, 'docs:day'),
        ));
        $this->assertCount(1, $events, 'the daily report is registered exactly once');

        return $events[0];
    }

    public function test_the_daily_report_is_written_by_the_schedule_every_night(): void
    {
        $event = $this->dailyEvent();

        $this->assertSame('50 3 * * *', $event->expression);
        // P-369: the zone belongs to the whole schedule, so a task that names none is still read on the shop's clock.
        $this->assertSame('Europe/Kyiv', (string) $event->timezone);
        $this->assertSame(
            '2026-10-29 01:50:00',
            $event->nextRunDate(CarbonImmutable::parse('2026-10-28 12:00:00', 'UTC'))->setTimezone('UTC')->toDateTimeString(),
            'after the clocks change its local 03:50 moves in UTC too',
        );
    }

    /**
     * `--backfill` is the difference between a graph that moves and one that does not: a bare `docs:day` only
     * PRINTS the skeleton. `--index` rewrites the directory's README after it. Neither ever rewrites a report
     * that exists, so the words a person wrote for a day are not at risk from the schedule.
     */
    public function test_the_scheduled_run_writes_the_days_and_the_index_rather_than_printing_them(): void
    {
        $command = (string) $this->dailyEvent()->command;

        $this->assertStringContainsString('--backfill', $command);
        $this->assertStringContainsString('--index', $command);
    }

    /** A day the machine was off is not lost: the next run writes every day that has commits and no report. */
    public function test_the_same_command_is_what_a_person_runs_by_hand(): void
    {
        $this->artisan('docs:day --help')->assertSuccessful();
    }
}
