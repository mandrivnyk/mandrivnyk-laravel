<?php

namespace Tests\Feature\Delivery;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Models\User;
use App\Modules\Delivery\Filament\Pages\NovaPoshtaDirectoryScreen;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\Models\NovaPoshtaLoad;
use App\Modules\Delivery\NovaPoshta\Directory;
use App\Modules\Rental\ShopTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Support\Delivery\FakeCarrier;
use Tests\TestCase;

/**
 * docs/tasks/P-367-a-load-that-missed-pages-reads-as-fresh.md. "Fresh" says that the last load answered EVERY page, not only that it
 * was recent. Everything here is the stand-in carrier: no number is a live one, and the live service is not asked.
 *
 * The measured case (the owner, 2026-10-18): 15 pages of 111 did not answer, the command exited 1, and `--status` said "fresh", code 0.
 */
class NovaPoshtaPartialLoadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    private const KEY = 'ZZ-NP-KEY-367';

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Http::swap(new HttpFactory);
        parent::tearDown();
    }

    private function uuid(int $n): string
    {
        return sprintf('00000000-0000-0000-0000-%012d', $n);
    }

    /** @return list<array<string, string>> $total working branches, five to a city */
    private function country(int $total): array
    {
        $rows = [];
        for ($i = 1; $i <= $total; $i++) {
            $city = intdiv($i - 1, 5) + 1;
            $rows[] = [
                'Ref' => $this->uuid($i), 'CityRef' => $this->uuid(1000000 + $city), 'CityDescription' => "Місто $city", 'SettlementAreaDescription' => 'Область',
                'Number' => (string) $i, 'Description' => "Відділення №$i", 'ShortAddress' => "вул. $i", 'CategoryOfWarehouse' => 'Branch', 'WarehouseStatus' => 'Working',
            ];
        }

        return $rows;
    }

    private function carrier(mixed $answer): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(['api.novaposhta.ua/*' => $answer]);
        config(['services.nova_poshta.key' => self::KEY]);
    }

    private function user(): User
    {
        $role = (new CreateRole)(null, 'Тестова', [Power::Setup]);

        return User::factory()->staff()->create(['role' => $role->code]);
    }

    private function statusOf(): array
    {
        $code = Artisan::call('nova-poshta:load', ['--status' => true]);

        return [$code, Artisan::output()];
    }

    /** 2 400 rows are 5 pages; pages 2, 3 and 5 give a 502, a timeout and a 429 - never three in a row that would fail the whole load, because page 4 answers. */
    private function loadMissingThreePages(): void
    {
        $this->carrier(FakeCarrier::missing(FakeCarrier::answering($this->country(2400)), [
            2 => Http::response('<html>bad gateway</html>', 502),
            3 => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 12001 milliseconds'),
            5 => Http::response('slow down', 429),
        ]));
        $this->assertSame(1, Artisan::call('nova-poshta:load'), Artisan::output());
    }

    public function test_a_load_that_missed_pages_reads_partial_with_the_number_and_the_status_fails(): void
    {
        $this->loadMissingThreePages();
        $directory = app(Directory::class);

        $this->assertSame('partial', $directory->state(), 'the date is today, and still it is not fresh');
        $this->assertTrue($directory->isUsable(), 'a partial directory is still offered to the checkout: it is what we have');
        $this->assertSame(3, NovaPoshtaLoad::query()->sole()->pages_failed);
        $this->assertNull($directory->lastFullLoad(), 'no load has answered every page yet');

        [$code, $out] = $this->statusOf();
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('State: partial.', $out);
        $this->assertStringContainsString('no answer to 3 pages (2, 3, 5)', $out);
        $this->assertStringContainsString('Last complete load (every page answered): never.', $out);
    }

    public function test_the_reasons_are_named_with_a_number_each_and_timeout_is_told_from_a_refused_connection(): void
    {
        $this->loadMissingThreePages();
        $this->assertSame(['http_502' => 1, 'timeout' => 1, 'http_429' => 1], app(Directory::class)->missedPages()['why']);

        // The same walk with two pages a refused connection, one a timeout, one a 502 - counted by reason, not lumped together.
        $this->carrier(FakeCarrier::missing(FakeCarrier::answering($this->country(4400)), [
            2 => fn () => throw new ConnectionException('Could not resolve host'),
            4 => fn () => throw new ConnectionException('Could not resolve host'),
            6 => fn () => throw new ConnectionException('cURL error 28: timed out'),
            8 => Http::response('<html>x</html>', 502),
        ]));
        Artisan::call('nova-poshta:load');
        $out = Artisan::output();

        $this->assertSame(['connection' => 2, 'timeout' => 1, 'http_502' => 1], app(Directory::class)->missedPages()['why']);
        $this->assertStringContainsString('4 pages did not answer', $out);
        $this->assertStringContainsString('why: connection: 2, http 502: 1, timeout: 1.', $out);
        $this->assertStringNotContainsString(self::KEY, $out);
    }

    public function test_the_list_of_missed_pages_is_whole_in_the_command_and_not_cut_at_ten(): void
    {
        // 31 pages (15 400 rows -> 31 pages), every second one from 2 to 30 does not answer: 15 pages, the figure of the first real load.
        $bad = [];
        for ($p = 2; $p <= 30; $p += 2) {
            $bad[$p] = Http::response('<html>bad gateway</html>', 502);
        }
        $this->carrier(FakeCarrier::missing(FakeCarrier::answering($this->country(15400)), $bad));

        $this->assertSame(1, Artisan::call('nova-poshta:load'));
        $out = Artisan::output();

        $this->assertStringContainsString('15 pages did not answer', $out);
        $this->assertStringContainsString('Pages: 2, 4, 6, 8, 10, 12, 14, 16, 18, 20, 22, 24, 26, 28, 30.', $out, 'all fifteen are named');
        $this->assertCount(15, app(Directory::class)->missedPages()['numbers']);
        $this->assertSame(15, NovaPoshtaLoad::query()->sole()->pages_failed);
        $this->assertStringContainsString('(2, 4, 6, 8, 10, 12, 14, 16, 18, 20, 22, 24, 26, 28, 30)', $this->statusOf()[1]);
    }

    public function test_a_full_load_after_a_partial_one_is_fresh_and_the_status_succeeds(): void
    {
        CarbonImmutable::setTestNow('2031-03-01 10:00:00');
        $this->loadMissingThreePages();
        $this->assertSame(1, $this->statusOf()[0]);

        CarbonImmutable::setTestNow('2031-03-01 10:05:00');
        $this->carrier(FakeCarrier::answering($this->country(2400)));
        $this->assertSame(0, Artisan::call('nova-poshta:load'), Artisan::output());

        $directory = app(Directory::class);
        $this->assertSame('fresh', $directory->state());
        $this->assertSame(0, NovaPoshtaLoad::query()->latest('id')->first()->pages_failed);
        $this->assertSame(['pages' => 0, 'numbers' => [], 'why' => []], $directory->missedPages());
        [$code, $out] = $this->statusOf();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('State: fresh.', $out);
        $this->assertStringContainsString('Last complete load (every page answered): 01.03.2031 12:05 (Europe/Kyiv).', $out);
    }

    public function test_the_status_exit_code_in_the_three_states_is_one_for_none_and_partial_and_zero_for_complete(): void
    {
        $this->assertSame([1, 'none'], [$this->statusOf()[0], app(Directory::class)->state()]);

        $this->loadMissingThreePages();
        $this->assertSame([1, 'partial'], [$this->statusOf()[0], app(Directory::class)->state()]);

        $this->carrier(FakeCarrier::answering($this->country(2400)));
        Artisan::call('nova-poshta:load');
        $this->assertSame([0, 'fresh'], [$this->statusOf()[0], app(Directory::class)->state()]);
    }

    public function test_a_partial_load_older_than_the_term_is_stale_and_the_last_full_date_stays_apart_from_the_last_load(): void
    {
        CarbonImmutable::setTestNow('2031-03-01 10:00:00');
        $this->carrier(FakeCarrier::answering($this->country(1200)));
        Artisan::call('nova-poshta:load');
        $full = NovaPoshtaLoad::query()->sole();

        CarbonImmutable::setTestNow('2031-03-03 10:00:00');
        $this->carrier(FakeCarrier::missing(FakeCarrier::answering($this->country(1200)), [2 => Http::response('x', 503)]));
        Artisan::call('nova-poshta:load');

        $directory = app(Directory::class);
        $this->assertSame('partial', $directory->state());
        $this->assertSame($full->id, $directory->lastFullLoad()->id, 'the last COMPLETE load is the first one, not the last');
        $this->assertSame('2031-03-03 10:00:00', $directory->lastLoad()->finished_at->toDateTimeString());

        CarbonImmutable::setTestNow('2031-03-20 10:00:00');
        $this->assertSame('stale', $directory->state(), 'past the term it is stale whatever else it is');
    }

    public function test_a_partial_load_still_removes_nothing(): void
    {
        $this->carrier(FakeCarrier::answering($this->country(1200)));
        Artisan::call('nova-poshta:load');
        $before = NovaPoshtaCity::count();

        $this->carrier(FakeCarrier::missing(FakeCarrier::answering($this->country(1200)), [2 => Http::response('x', 502)]));
        Artisan::call('nova-poshta:load');

        $this->assertSame($before, NovaPoshtaCity::count());
        $this->assertStringContainsString('removed: 0 cities, 0 branches', Artisan::output());
    }

    public function test_the_screen_over_http_says_partial_with_the_date_of_the_last_full_load_apart(): void
    {
        // P-457: the line carries the MINUTE of the moment it was written, and the assertion at the end asks the clock again. Left running, the minute
        // can turn between the two (the window is a few tenths of a second wide, measured with a probe that waited for the edge). A frozen clock makes both the same minute.
        $this->freezeTime();
        $full = NovaPoshtaLoad::create(['finished_at' => now()->subDays(2), 'cities' => 2, 'branches' => 3]);
        NovaPoshtaCity::create(['ref' => 'a', 'name' => 'Місто', 'area' => 'Область', 'load_id' => $full->id]);
        NovaPoshtaLoad::create([
            'finished_at' => now(), 'cities' => 2, 'branches' => 3, 'pages_failed' => 3,
            'failed_pages' => [4, 6, 9], 'failed_why' => ['http_502' => 2, 'timeout' => 1],
        ]);
        $this->actingAs($this->user());

        $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertOk()
            ->assertSee('data-np-state="partial"', false)
            ->assertSee('Довідник неповний: останнє завантаження не отримало відповіді на 3 стор.')
            ->assertSee('data-np-pages-failed>3<', false)
            ->assertSee('data-np-full-loaded>'.ShopTime::format($full->finished_at).'<', false)
            ->assertSee('data-np-loaded>'.ShopTime::format(now()).'<', false)
            ->assertSee('class="adm-np-warn"', false)
            ->assertSee('4, 6, 9')
            ->assertSee('код відповіді 502')
            ->assertSee('не відповіла вчасно (таймаут)')
            ->assertDontSee('Довідник свіжий');
    }

    public function test_the_screen_says_how_many_pages_it_does_not_show(): void
    {
        $all = range(2, 121);
        NovaPoshtaCity::create(['ref' => 'a', 'name' => 'Місто', 'area' => 'Область', 'load_id' => NovaPoshtaLoad::create(['finished_at' => now(), 'cities' => 1, 'branches' => 1, 'pages_failed' => 120, 'failed_pages' => $all, 'failed_why' => ['http_429' => 120]])->id]);
        $this->actingAs($this->user());

        $summary = (new NovaPoshtaDirectoryScreen)->summary();
        $this->assertSame(120 - NovaPoshtaDirectoryScreen::PAGES_SHOWN, $summary['pages_not_shown']);
        $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertOk()
            ->assertSee('і ще '.(120 - NovaPoshtaDirectoryScreen::PAGES_SHOWN).' не показано')
            ->assertSee('служба обмежила частоту запитів (код 429)');
    }

    public function test_a_complete_directory_shows_no_missed_block_on_the_screen(): void
    {
        NovaPoshtaCity::create(['ref' => 'a', 'name' => 'Місто', 'area' => 'Область', 'load_id' => NovaPoshtaLoad::create(['finished_at' => now(), 'cities' => 1, 'branches' => 1])->id]);
        $this->actingAs($this->user());

        $this->get(NovaPoshtaDirectoryScreen::getUrl())->assertOk()
            ->assertSee('data-np-state="fresh"', false)
            ->assertSee('data-np-pages-failed>0<', false)
            ->assertDontSee('data-np-missed', false)
            ->assertDontSee('adm-np-warn', false);
    }
}
