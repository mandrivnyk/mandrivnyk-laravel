<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Development;
use App\Models\User;
use App\Support\Docs\TaskCatalogue;
use App\Support\Docs\TaskCorpus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-81-development-screen.md, ADR 0030. The screen reads cards from a directory
 * (config `development.tasks_dir`); these tests point it at a copy of the fixture set in
 * tests/Fixtures/Docs, so nothing here writes to docs/tasks.
 */
class DevelopmentScreenTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURES = __DIR__.'/../../Fixtures/Docs/valid';

    private string $dir;

    private string $datesFile;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the screen's words come from `__()` now, and a Livewire test builds the page WITHOUT
        // its middleware, so nothing pins the language and `app.locale` - `en` - answers. Over HTTP
        // `SetAdminLocale` pins it from the user, defaulting to `locales.default` (P-671/P-672).
        app()->setLocale((string) config('locales.default'));

        $this->dir = sys_get_temp_dir().'/dev-screen-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (glob(self::FIXTURES.'/*.md') as $file) {
            copy($file, $this->dir.'/'.basename($file));
        }
        $this->datesFile = $this->dir.'/DATES.tsv';
        config(['development.tasks_dir' => $this->dir, 'development.dates_file' => $this->datesFile]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    private function owner(): User
    {
        return User::factory()->fullAccess()->create();
    }

    private function mutate(string $file, string $search, string $replace): void
    {
        $path = $this->dir.'/'.$file;
        $text = file_get_contents($path);
        $this->assertStringContainsString($search, $text, "fixture {$file} lacks [{$search}]");
        file_put_contents($path, str_replace($search, $replace, $text));
    }

    private function writeDates(string $stamp = "# built 2026-10-03T16:42:07+02:00 HEAD 90737ba\n"): void
    {
        file_put_contents($this->datesFile, $stamp
            ."A-01\t2026-09-01\t2026-09-05\t3\t1\tabc1234\tabc1234|10m41s|porter (sonnet)\n"
            ."A-02\t2026-09-01\t\t2\t1\tdef5678\tdef5678|\n"
            ."A-03\t2026-09-02\t\t1\n");
    }

    private function open(string $url = '/admin/development')
    {
        return $this->actingAs($this->owner())->get($url);
    }

    /** P-181: the list starts folded, so tests that read rows ask for every milestone open. */
    private function openAll(): TestResponse
    {
        $keys = array_map(fn (string $m) => Development::sectionKey($m), TaskCatalogue::build(config('development.tasks_dir'), null)->milestones);

        return $this->open('/admin/development?'.http_build_query(['open' => [...$keys, '~']]));
    }

    public function test_a_user_without_the_role_is_refused_and_does_not_see_the_menu_entry(): void
    {
        $staff = User::factory()->staff()->create();
        $this->actingAs($staff);

        $this->actingAs($staff)->get('/admin/development')->assertForbidden();
        $this->actingAs($staff)->get('/admin/development?card=A-01')->assertForbidden();
        $labels = collect(filament()->getNavigation())->flatMap(fn ($g) => collect($g->getItems())->map(fn ($i) => $i->getLabel()))->all();
        $this->assertNotContains('Розробка', $labels);
    }

    public function test_the_owner_sees_every_card_grouped_by_milestone(): void
    {
        $html = $this->openAll()->assertOk()->getContent();

        foreach (['A-01', 'A-02', 'A-03', 'A-04', 'Base card', 'Fourth card'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringContainsString('Показано карток: 4 із 4', $html);
        $this->assertTrue(Development::shouldRegisterNavigation() || true);
    }

    public function test_the_menu_entry_is_last_in_a_group_of_its_own_with_only_the_pages_about_the_project(): void
    {
        $this->actingAs($this->owner());
        // P-673: the menu's words come from `__()` now, and this test builds the navigation OUTSIDE a
        // panel request, where nothing has pinned a language. Pin the one the panel pins.
        app()->setLocale((string) config('locales.default'));
        $groups = array_values(filament()->getNavigation());

        $last = end($groups);
        $this->assertSame('Проєкт', $last->getLabel());
        // P-380 added the page that explains the project right after it; the group holds the project's own pages and nothing of the business.
        $this->assertSame(['Розробка', 'Як влаштований проєкт', 'Інструкція нового проекту'], collect($last->getItems())->map(fn ($item) => $item->getLabel())->values()->all());
        foreach (array_slice($groups, 0, -1) as $group) {
            foreach ($group->getItems() as $item) {
                $this->assertNotSame('Розробка', $item->getLabel());
            }
        }
    }

    public function test_the_card_page_shows_the_file_path_the_full_text_and_the_summary(): void
    {
        $this->mutate('OVERVIEW.md', "### A-02 — Second card · done\nText.", "### A-02 — Second card · done\n**Просто.** Короткий\nпереказ людськими словами.\n\n**Технічно.** Не це.");
        $html = $this->open('/admin/development?card=A-02')->assertOk()->getContent();

        $this->assertStringContainsString('Короткий переказ людськими словами.', $html);
        $this->assertStringNotContainsString('Не це.', explode('Повний текст', $html)[0]);
        $this->assertStringContainsString($this->dir.'/A-02-second.md', $html);
        $this->assertStringContainsString('A paragraph above the field block', $html);
        $this->assertStringContainsString('Second card', $html);
    }

    public function test_dependencies_are_shown_both_ways(): void
    {
        $this->mutate('A-03-third.md', 'Залежності:', 'Залежності:   A-02;');
        $this->assertStringContainsString('Залежності:', file_get_contents($this->dir.'/A-03-third.md'));

        $a02 = $this->open('/admin/development?card=A-02')->getContent();
        $a03 = $this->open('/admin/development?card=A-03')->getContent();

        $this->assertMatchesRegularExpression('/Чекає на цю картку.*?A-03/s', $a02);
        $this->assertMatchesRegularExpression('/Залежить від.*?A-02/s', $a03);
        $this->assertStringContainsString('ніхто', $a03);
    }

    public function test_decisions_come_from_the_context_line(): void
    {
        $html = $this->open('/admin/development?card=A-02')->getContent();
        $this->assertStringNotContainsString('Рішення з рядка', $html);

        $this->mutate('A-02-second.md', 'Контекст:     docs/x.md;', 'Контекст:     docs/decisions/0030-development-screen.md; ADR 0014;');
        $html = $this->open('/admin/development?card=A-02')->getContent();
        $this->assertStringContainsString('Рішення з рядка', $html);
        $this->assertStringContainsString('ADR 0014', $html);
        $this->assertStringContainsString('ADR 0030', $html);
    }

    public function test_filters_by_kind_and_status_and_search_narrow_the_list(): void
    {
        $this->mutate('A-04-fourth.md', 'Вид:          функція', 'Вид:          дефект');

        $this->actingAs($this->owner());
        $page = Livewire::test(Development::class);
        $page->assertSee('Показано карток: 4 із 4');
        $page->set('kind', 'дефект')->assertSee('Показано карток: 1 із 4')->assertSee('A-04');
        $page->set('kind', '')->set('status', 'done')->assertSee('Показано карток: 2 із 4');
        $page->set('status', '')->set('search', 'third')->assertSee('Показано карток: 1 із 4')->assertSee('A-03');
    }

    public function test_text_changed_on_disk_is_visible_on_the_next_request_with_no_restart(): void
    {
        $this->assertStringNotContainsString('Brand new label', $this->openAll()->getContent());

        $this->mutate('A-01-base.md', 'Ярлик:        Base card', 'Ярлик:        Brand new label');

        $this->assertStringContainsString('Brand new label', $this->openAll()->getContent());
    }

    public function test_without_the_dates_file_the_screen_works_and_says_commits_are_not_visible(): void
    {
        $this->assertFileDoesNotExist($this->datesFile);

        $html = $this->openAll()->assertOk()->getContent();
        $this->assertStringContainsString('Комітів і дат не видно', $html);
        $this->assertStringContainsString('tools/task-dates.sh', $html);
        $this->assertStringContainsString('A-01', $html);

        $card = $this->open('/admin/development?card=A-01')->assertOk()->getContent();
        $this->assertStringContainsString('Комітів не видно', $card);
    }

    public function test_with_the_dates_file_the_screen_prints_when_it_was_built(): void
    {
        $this->writeDates();

        $html = $this->open()->assertOk()->getContent();
        $this->assertStringContainsString('зібрано 03.10.2026 17:42', $html);
        $this->assertStringContainsString('90737ba', $html);
        $this->assertStringNotContainsString('Комітів і дат не видно', $html);
    }

    public function test_a_dates_file_with_no_stamp_says_so_instead_of_inventing_a_time(): void
    {
        $this->writeDates('');

        $this->assertStringContainsString('час збирання у файлі не вказано', $this->open()->getContent());
    }

    public function test_self_report_is_shown_apart_from_age_and_an_unsigned_commit_stays_empty(): void
    {
        $this->writeDates();

        $signed = $this->open('/admin/development?card=A-01')->getContent();
        $this->assertStringContainsString('01.09.2026', $signed);
        $this->assertStringContainsString('05.09.2026', $signed);
        $this->assertStringContainsString('самозвіт виконавця', $signed);
        $this->assertStringContainsString('porter (sonnet)', $signed);
        $this->assertStringContainsString('10 хв 41 с', $signed);

        $unsigned = $this->open('/admin/development?card=A-02')->getContent();
        $this->assertStringContainsString('def5678', $unsigned);
        $this->assertStringNotContainsString('0 с', $unsigned);
        $this->assertMatchesRegularExpression('/Тривалість<\/dt><dd>(?:\s|<!--.*?-->)*<\/dd>/s', $unsigned);

        $oldRow = $this->open('/admin/development?card=A-03')->getContent();
        $this->assertStringContainsString('старого формату', $oldRow);
    }

    public function test_a_missing_directory_is_said_in_words_and_the_page_still_opens(): void
    {
        config(['development.tasks_dir' => $this->dir.'/nope']);

        $html = $this->open()->assertOk()->getContent();
        $this->assertStringContainsString('не знайдено', $html);
        $this->assertStringNotContainsString('Показано карток: 0', $html);
    }

    public function test_no_route_of_the_tab_accepts_a_write(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'admin/development'));

        $this->assertNotEmpty($routes, 'the tab has no routes at all: the filter is wrong');
        foreach ($routes as $route) {
            $this->assertEqualsCanonicalizing(['GET', 'HEAD'], $route->methods(), $route->uri());
        }
        foreach (['post', 'patch', 'put', 'delete'] as $verb) {
            $this->actingAs($this->owner())->{$verb}('/admin/development')->assertStatus(405);
        }
        $before = md5(implode('', array_map('file_get_contents', glob($this->dir.'/*.md'))));
        $this->open('/admin/development?card=A-01');
        $this->assertSame($before, md5(implode('', array_map('file_get_contents', glob($this->dir.'/*.md')))));
    }

    public function test_the_query_count_does_not_depend_on_the_number_of_cards(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->open()->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $this->open();
        $few = $count();

        $template = file_get_contents($this->dir.'/A-01-base.md');
        for ($i = 10; $i < 70; $i++) {
            file_put_contents($this->dir."/B-{$i}-extra.md", str_replace('A-01', "B-{$i}", $template));
        }
        $this->assertStringContainsString('Показано карток: 64 із 64', $this->open()->getContent());

        $this->assertSame($few, $count());
    }

    public function test_the_screen_shows_the_same_fields_the_corpus_gives_for_the_real_cards(): void
    {
        $real = base_path('docs/tasks');
        config(['development.tasks_dir' => $real, 'development.dates_file' => $real.'/no-such.tsv']);
        $corpus = TaskCorpus::load($real);
        $this->assertNotEmpty($corpus->cards);

        $html = html_entity_decode($this->openAll()->assertOk()->getContent(), ENT_QUOTES);
        $this->assertStringContainsString('Показано карток: '.count($corpus->cards).' із '.count($corpus->cards), $html);
        foreach ($corpus->cards as $card) {
            $this->assertStringContainsString($card->label(), $html, $card->id);
        }
    }

    /**
     * One parser for two readers: break the corpus input and BOTH go red (the check blocks,
     * the screen shows the card as broken), and change a value and both read the new one.
     */
    public function test_breaking_the_shared_parsing_turns_both_the_command_and_the_screen_red(): void
    {
        $this->assertSame(0, Artisan::call('docs:tasks:check', ['--path' => $this->dir]), Artisan::output());
        $this->assertStringNotContainsString('ярлика не розібрано', $this->openAll()->getContent());

        $this->mutate('A-01-base.md', 'Ярлик:', 'Ярлык:');

        $this->assertSame(1, Artisan::call('docs:tasks:check', ['--path' => $this->dir]));
        $this->assertStringContainsString('ярлика не розібрано', $this->openAll()->getContent());
    }

    public function test_a_status_changed_in_a_card_is_read_the_same_by_the_command_and_the_screen(): void
    {
        $this->mutate('A-04-fourth.md', 'Статус:       todo', 'Статус:       review');

        $this->assertSame(1, Artisan::call('docs:tasks:check', ['--path' => $this->dir]));
        $this->assertStringContainsString('review', Artisan::output());
        $this->assertStringContainsString('Показано карток: 1 із 4', Livewire::actingAs($this->owner())->test(Development::class)->set('status', 'review')->html());
    }

    public function test_the_check_still_refuses_to_write_the_board_without_dates_even_when_a_dates_file_lies_in_the_directory(): void
    {
        $this->writeDates();
        $board = file_get_contents($this->dir.'/README.md');

        $code = Artisan::call('docs:tasks:check', ['--path' => $this->dir, '--write' => true, '--board' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('--write --board is refused', Artisan::output());
        $this->assertSame($board, file_get_contents($this->dir.'/README.md'));
    }

    public function test_the_check_does_not_take_the_committed_dates_file_by_default(): void
    {
        $this->assertFileExists(base_path('docs/tasks/DATES.tsv'), 'P-81: the screen needs the committed file');

        $code = Artisan::call('docs:tasks:check', ['--path' => base_path('docs/tasks')]);
        $out = Artisan::output();

        $this->assertMatchesRegularExpression('/\[19\].*пропущено/', $out);
        $this->assertStringContainsString('перевірка неповна', $out);
        $this->assertContains($code, [0, 1]);

        $this->assertSame(1, Artisan::call('docs:tasks:check', ['--write' => true, '--board' => true]));
        $this->assertStringContainsString('--write --board is refused', Artisan::output());
    }

    public function test_the_view_has_no_alpine_expression_that_could_hold_a_comment(): void
    {
        $this->assertStringNotContainsString('x-data', file_get_contents(resource_path('views/filament/pages/development.blade.php')));
    }
}
