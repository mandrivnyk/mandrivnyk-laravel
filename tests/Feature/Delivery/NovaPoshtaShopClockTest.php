<?php

namespace Tests\Feature\Delivery;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Models\User;
use App\Modules\Delivery\Filament\Pages\NovaPoshtaDirectoryScreen;
use App\Modules\Delivery\Models\NovaPoshtaLoad;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * docs/tasks/P-369-half-past-three-is-not-night.md: "at night" is 03:30 on the clock of the shop, the same moment is
 * called by the same time on the screen and in the console, and the zone is named in both. UTC stays in the database.
 * The hours below are typed literally on purpose: a test that converted them with the helper under test would pass
 * whatever the helper did.
 */
class NovaPoshtaShopClockTest extends TestCase
{
    use RefreshDatabase;

    private function nightEvent(): Event
    {
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            fn (Event $e) => str_contains((string) $e->command, 'nova-poshta:load'),
        ));
        $this->assertCount(1, $events);

        return $events[0];
    }

    public function test_the_night_run_is_half_past_three_in_the_shop_before_and_after_the_clocks_change(): void
    {
        $event = $this->nightEvent();
        $this->assertSame('30 3 * * *', $event->expression);
        $this->assertSame('Europe/Kyiv', (string) $event->timezone);

        // 2026-10-25 04:00 Kyiv summer time (UTC+3) turns the clock back to 03:00 (UTC+2).
        $before = $event->nextRunDate(CarbonImmutable::parse('2026-10-20 12:00:00', 'UTC'))->setTimezone('UTC');
        $after = $event->nextRunDate(CarbonImmutable::parse('2026-10-28 12:00:00', 'UTC'))->setTimezone('UTC');

        $this->assertSame('2026-10-21 00:30:00', $before->toDateTimeString(), 'before the change: 03:30 Kyiv is 00:30 UTC');
        $this->assertSame('2026-10-29 01:30:00', $after->toDateTimeString(), 'after the change: 03:30 Kyiv is 01:30 UTC');
        $this->assertSame('03:30', $before->setTimezone('Europe/Kyiv')->format('H:i'));
        $this->assertSame('03:30', $after->setTimezone('Europe/Kyiv')->format('H:i'));
    }

    /**
     * The owner's decision of 2026-10-19: the zone belongs to the SCHEDULE, not to one task of it. There is one task
     * today, so the difference is invisible - which is why it would still be invisible when someone adds a second one.
     */
    public function test_a_task_nobody_gave_a_zone_to_is_read_on_the_shop_clock_as_well(): void
    {
        $added = app(Schedule::class)->command('inspire')->dailyAt('03:30');

        $this->assertSame('Europe/Kyiv', (string) $added->timezone);
        $this->assertSame(
            '2026-10-29 01:30:00',
            $added->nextRunDate(CarbonImmutable::parse('2026-10-28 12:00:00', 'UTC'))->setTimezone('UTC')->toDateTimeString(),
            'after the clocks change its local 03:30 has moved in UTC too',
        );
    }

    public function test_the_console_and_the_screen_name_one_load_by_one_time_and_the_zone(): void
    {
        // 21:18 UTC on the 18th is 00:18 on the 19th in Kyiv: the pair that parted by a day.
        NovaPoshtaLoad::create(['finished_at' => '2026-10-18 21:18:32', 'cities' => 0, 'branches' => 0]);
        $role = (new CreateRole)(null, 'Тестова', [Power::Setup]);
        $this->actingAs(User::factory()->staff()->create(['role' => $role->code]));

        Artisan::call('nova-poshta:load', ['--status' => true]);
        $console = Artisan::output();
        $screen = (new NovaPoshtaDirectoryScreen)->summary()['loaded'];

        $this->assertSame('19.10.2026 00:18', $screen);
        $this->assertStringContainsString('Last load: 19.10.2026 00:18 (Europe/Kyiv).', $console);
        $this->assertStringContainsString('Last complete load (every page answered): 19.10.2026 00:18 (Europe/Kyiv).', $console);
        $this->assertStringNotContainsString('2026-10-18', $console);

        $this->get(NovaPoshtaDirectoryScreen::getUrl())
            ->assertOk()
            ->assertSee('data-np-loaded>19.10.2026 00:18<', false)
            ->assertSee('Оновлено (Europe/Kyiv)', false);
    }
}
