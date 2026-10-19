<?php

namespace Tests\Feature\Delivery;

use App\Access\Power;
use App\Models\User;
use App\Modules\Delivery\Filament\Pages\NovaPoshtaDirectoryScreen;
use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\Models\NovaPoshtaLoad;
use App\Modules\Delivery\NovaPoshta\Directory;
use App\Modules\Rental\ShopTime;
use App\Access\Actions\CreateRole;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * docs/tasks/P-354-a-directory-nobody-can-see.md.
 *
 * 1. The state of the directory is on an admin screen: cities, branches, the date, and a warning once the
 *    directory is older than `fresh_days` (proved by moving the date, not by waiting).
 * 2. Without the key the night run does not start and the log gets nothing.
 * 3. By hand, without the key, the command says so in words and fails.
 * 4. With the key a failed load is still logged.
 */
class NovaPoshtaDirectoryStateTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'ZZ-NP-SECRET-354';

    private function directory(int $daysAgo): void
    {
        $load = NovaPoshtaLoad::create(['finished_at' => now()->subDays($daysAgo), 'cities' => 2, 'branches' => 3]);
        foreach (['a', 'b'] as $ref) {
            NovaPoshtaCity::create(['ref' => $ref, 'name' => 'Місто '.$ref, 'area' => 'Область', 'load_id' => $load->id]);
        }
        foreach (['x', 'y', 'z'] as $n => $ref) {
            NovaPoshtaBranch::create(['ref' => $ref, 'city_ref' => 'a', 'number' => $n + 1, 'name' => 'Відділення '.$ref, 'address' => 'вул. '.$ref, 'load_id' => $load->id]);
        }
    }

    private function user(Power ...$powers): User
    {
        $role = (new CreateRole)(null, 'Тестова', $powers);

        return User::factory()->staff()->create(['role' => $role->code]);
    }

    private function nightEvent(): Event
    {
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            fn (Event $e) => str_contains((string) $e->command, 'nova-poshta:load'),
        ));
        $this->assertCount(1, $events, 'the night load is scheduled once');
        $this->assertSame('30 3 * * *', $events[0]->expression);

        return $events[0];
    }

    /** The log of this test only: the shared laravel.log is written by other tests running beside this one. */
    private function ownLog(): string
    {
        $path = sys_get_temp_dir().'/p354-'.uniqid().'.log';
        config(['logging.default' => 'p354', 'logging.channels.p354' => ['driver' => 'single', 'path' => $path]]);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    private function lines(string $path): int
    {
        return is_file($path) ? count(file($path)) : 0;
    }

    // 1. the screen

    public function test_the_screen_shows_cities_branches_and_the_date_over_real_http(): void
    {
        $this->directory(2);
        $this->actingAs($this->user(Power::Setup));

        $this->get(NovaPoshtaDirectoryScreen::getUrl())
            ->assertOk()
            ->assertSee('data-np-state="fresh"', false)
            ->assertSeeInOrder(['data-np-cities>2<', 'data-np-branches>3<'], false)
            ->assertSee('Довідник свіжий: міст 2, відділень 3', false)
            ->assertDontSee('adm-np-warn', false);
    }

    public function test_the_warning_appears_when_the_directory_is_older_than_fresh_days_and_not_before(): void
    {
        $this->directory(0);
        $this->actingAs($this->user(Power::Setup));
        $days = (int) config('services.nova_poshta.fresh_days');

        // moving the date, not waiting: the same rows, read at three moments
        foreach ([[$days - 1, 'fresh'], [$days + 1, 'stale']] as [$ago, $state]) {
            NovaPoshtaLoad::query()->update(['finished_at' => now()->subDays($ago)]);
            $page = $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertOk()->assertSee('data-np-state="'.$state.'"', false);
            $state === 'stale'
                ? $page->assertSee('class="adm-np-warn"', false)->assertSee('Довідник застарів', false)->assertSee('це '.($days + 1).' дн. тому', false)
                : $page->assertDontSee('adm-np-warn', false);
        }
    }

    public function test_an_empty_directory_is_said_as_numbers_and_warns(): void
    {
        $this->actingAs($this->user(Power::Setup));

        $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertOk()
            ->assertSee('data-np-state="none"', false)
            ->assertSee('Довідника немає: міст 0, відділень 0.')
            ->assertSee('ніколи')
            ->assertSee('class="adm-np-warn"', false);
    }

    /** P-358: a city the night run could not refresh keeps its rows, and the screen says how many such cities there are and since when. */
    public function test_the_screen_says_how_many_cities_are_stale_and_since_when(): void
    {
        $this->directory(1);
        $this->actingAs($this->user(Power::Setup));

        $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertOk()
            ->assertSee('data-np-stale>0<', false)
            ->assertDontSee('data-np-stale-since', false);

        // The next load got one city through and skipped the other, which keeps its rows under the older load.
        $skipped = NovaPoshtaLoad::query()->sole();
        $last = NovaPoshtaLoad::create(['finished_at' => now(), 'cities' => 1, 'branches' => 3]);
        NovaPoshtaCity::query()->where('ref', 'b')->update(['load_id' => $last->id]);

        $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertOk()
            ->assertSee('data-np-stale>1<', false)
            ->assertSee('data-np-stale-since>'.ShopTime::format($skipped->finished_at).'<', false)
            ->assertSee('і їх рядки лежать з '.ShopTime::format($skipped->finished_at));

        $this->assertSame(1, app(Directory::class)->staleCities()['count'], 'the screen and the directory say the same');
    }

    public function test_the_screen_reads_the_rule_the_command_status_reads(): void
    {
        $this->actingAs($this->user(Power::Setup));
        foreach ([1, 30] as $ago) {
            NovaPoshtaLoad::query()->delete();
            NovaPoshtaCity::query()->delete();
            NovaPoshtaBranch::query()->delete();
            $this->directory($ago);
            $code = Artisan::call('nova-poshta:load', ['--status' => true]);
            $state = (new NovaPoshtaDirectoryScreen)->summary()['state'];
            $this->assertSame($code === 0, $state === 'fresh', 'one answer from two doors, at '.$ago.' days');
        }
    }

    public function test_only_the_setup_power_opens_it_and_a_guest_goes_to_the_login(): void
    {
        $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertRedirect();

        $this->actingAs($this->user(Power::Orders, Power::Rental));
        $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertForbidden();

        $this->actingAs($this->user(Power::Setup));
        $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertOk();

        $this->actingAs(User::factory()->fullAccess()->create());
        $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertOk();
    }

    // 2. the night run

    public function test_without_the_key_the_night_run_is_skipped_and_the_log_gets_nothing(): void
    {
        config(['services.nova_poshta.key' => null]);
        Http::fake();
        $event = $this->nightEvent();
        $log = $this->ownLog();
        $before = $this->lines($log);

        $this->assertFalse($event->filtersPass($this->app), 'the skip filter holds the event back');
        $this->travelTo(now(ShopTime::zone())->setTime(3, 30));
        $this->assertTrue($event->isDue($this->app), 'it is the hour, so only the key decides');
        $this->assertSame(0, Artisan::call('schedule:run'), 'the scheduler itself runs clean');

        Http::assertNothingSent();
        $this->assertSame(0, $before);
        $this->assertSame($before, $this->lines($log), 'log lines before and after the run are the same number');
    }

    public function test_with_the_key_the_night_run_is_not_held_back(): void
    {
        config(['services.nova_poshta.key' => self::KEY]);

        $this->assertTrue($this->nightEvent()->filtersPass($this->app));
    }

    // 3. by hand without the key

    public function test_by_hand_without_the_key_it_says_so_in_words_and_fails(): void
    {
        config(['services.nova_poshta.key' => null]);
        Http::fake();

        $code = Artisan::call('nova-poshta:load');
        $out = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The key of Nova Poshta is not set', $out);
        Http::assertNothingSent();
    }

    // 4. a real failure, with the key

    public function test_with_the_key_a_failed_load_is_still_logged_and_fails(): void
    {
        config(['services.nova_poshta.key' => self::KEY]);
        Http::fake(fn () => throw new ConnectionException('cURL error 7 for '.self::KEY));
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function (...$args) use (&$logged): void {
            $logged[] = json_encode($args, JSON_UNESCAPED_UNICODE);
        });

        $code = Artisan::call('nova-poshta:load');

        $this->assertSame(1, $code);
        $this->assertCount(1, $logged);
        $this->assertStringContainsString('transport', $logged[0]);
        $this->assertStringNotContainsString(self::KEY, $logged[0].Artisan::output());
    }
}
