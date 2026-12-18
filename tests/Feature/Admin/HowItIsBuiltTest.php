<?php

namespace Tests\Feature\Admin;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Filament\Pages\Development;
use App\Filament\Pages\HowItIsBuilt;
use App\Models\User;
use App\Support\Project\Blueprint;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * docs/tasks/P-380-the-project-explains-how-it-is-built.md: the page that explains how the project is built.
 *
 * The rule of the page is "prose is written once, numbers are read every time", so most of this file is one claim
 * per number: the figure on the page equals what an independent reading of its source gives. "Independent" matters:
 * each expectation below is computed by a different route than {@see Blueprint} takes (another regular expression,
 * a directory listing, the framework's own registry), because a test that repeats the reader proves only that the
 * reader repeats itself.
 *
 * Every probe and every guard has a test that makes it fire. A rule no test has made fire is not a rule (P-116).
 */
class HowItIsBuiltTest extends TestCase
{
    use RefreshDatabase;

    private ?string $tmp = null;

    protected function tearDown(): void
    {
        if ($this->tmp !== null) {
            $this->rrmdir($this->tmp);
        }

        parent::tearDown();
    }

    // ---- helpers ------------------------------------------------------------------------------------------

    private function owner(): User
    {
        return User::factory()->fullAccess()->create();
    }

    private function html(): string
    {
        return html_entity_decode($this->actingAs($this->owner())->get(HowItIsBuilt::getUrl())->assertOk()->getContent(), ENT_QUOTES);
    }

    /** The printed value of one fact, or null when the page has no such fact. */
    private function fact(string $html, string $key): ?string
    {
        if (! preg_match('#data-fact="'.preg_quote($key, '#').'">.*?data-fact-value>(.*?)</strong>#s', $html, $m)) {
            return null;
        }

        return trim(strip_tags($m[1]));
    }

    private function root(): string
    {
        return base_path();
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents($this->root().'/'.$relative);
    }

    /** A copy of what the reader looks at, in a temporary directory, to be changed by a test. */
    private function copyOfRoot(): string
    {
        $this->tmp = sys_get_temp_dir().'/how-built-'.bin2hex(random_bytes(6));
        mkdir($this->tmp.'/docs/decisions', 0777, true);
        mkdir($this->tmp.'/docs/tasks', 0777, true);
        mkdir($this->tmp.'/.claude/agents', 0777, true);
        foreach (['compose.yaml', 'composer.lock', 'CLAUDE.md', '.gitignore', '.env.example', '.claude/settings.json'] as $f) {
            copy($this->root().'/'.$f, $this->tmp.'/'.$f);
        }
        foreach (glob($this->root().'/.claude/agents/*.md') as $f) {
            copy($f, $this->tmp.'/.claude/agents/'.basename($f));
        }
        foreach (glob($this->root().'/docs/decisions/[0-9]*.md') as $f) {
            copy($f, $this->tmp.'/docs/decisions/'.basename($f));
        }

        return $this->tmp;
    }

    private function rrmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            is_dir("{$dir}/{$f}") ? $this->rrmdir("{$dir}/{$f}") : unlink("{$dir}/{$f}");
        }
        rmdir($dir);
    }

    private function pageOver(string $root): string
    {
        $this->app->instance(Blueprint::class, new Blueprint($root));

        return $this->html();
    }

    // ---- access: the same as the Розробка screen ----------------------------------------------------------

    public function test_the_page_opens_over_real_http_for_full_access_and_sits_in_the_group_of_development(): void
    {
        $html = $this->html();

        $this->assertStringContainsString('data-how-built', $html);
        $this->assertSame('Проєкт', $this->groupOf(HowItIsBuilt::class));
        $this->assertSame($this->groupOf(Development::class), $this->groupOf(HowItIsBuilt::class));
        $this->assertSame(1, preg_match('#fi-sidebar-group[^>]*>.*?Проєкт.*?Як влаштований проєкт#s', $html), 'the menu entry sits under the group');
    }

    public function test_access_is_the_power_of_development_and_nothing_else(): void
    {
        $manager = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Менеджер', [Power::Clients, Power::Orders, Power::Rental, Power::Deposits, Power::Fleet, Power::Setup, Power::Catalogue])->code]);
        $this->actingAs($manager)->get(HowItIsBuilt::getUrl())->assertForbidden();
        $this->actingAs($manager)->get(Development::getUrl())->assertForbidden();

        $developer = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Розробник', [Power::Development])->code]);
        $this->actingAs($developer)->get(HowItIsBuilt::getUrl())->assertOk();
        $this->actingAs($developer)->get(Development::getUrl())->assertOk();

        foreach ([$manager, $developer, $this->owner()] as $user) {
            $this->actingAs($user);
            $this->assertSame(Development::canAccess(), HowItIsBuilt::canAccess(), 'the two pages open for the same people');
        }
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get(HowItIsBuilt::getUrl())->assertRedirect();
    }

    /**
     * P-673: the group is no longer a static property - it cannot be, since a property cannot call
     * `__()` - so it is asked of the method, with the locale held where the panel holds it for a
     * member of staff who has chosen nothing (`config('locales.default')`, P-671/P-672). Reflection
     * on the gone property returned an empty string and said nothing about the menu.
     */
    private function groupOf(string $page): string
    {
        $previous = app()->getLocale();
        app()->setLocale((string) config('locales.default'));

        try {
            return (string) $page::getNavigationGroup();
        } finally {
            app()->setLocale($previous);
        }
    }

    // ---- the rule of the page: no digit typed in the template ----------------------------------------------

    /** The template files of the page, whole. */
    private function templates(): array
    {
        return array_merge([resource_path('views/filament/pages/how-it-is-built.blade.php')], glob(resource_path('views/filament/pages/how-it-is-built/*.blade.php')));
    }

    /** Digits outside class names and heading tag names (an `h` and a digit is the tag, not a number). */
    private function digitsIn(string $template): int
    {
        $text = preg_replace('/class="[^"]*"/', '', $template);
        $text = preg_replace('#</?h[1-6]\b#', '', (string) $text);

        return preg_match_all('/\d/', (string) $text);
    }

    public function test_the_template_types_no_digit_outside_class_names(): void
    {
        $files = $this->templates();
        $this->assertGreaterThanOrEqual(4, count($files), 'the reader looks at the page and its three partials');
        foreach ($files as $file) {
            $this->assertSame(0, $this->digitsIn((string) file_get_contents($file)), basename($file).' types a digit');
        }
    }

    public function test_the_digit_reader_does_catch_a_digit(): void
    {
        $this->assertSame(1, $this->digitsIn('<p>about 7 things</p>'));
        $this->assertSame(1, $this->digitsIn('{{-- 7 --}}'));
        $this->assertSame(0, $this->digitsIn('<h2 class="a-h2-b">x</h2>'));
        $this->assertSame(2, $this->digitsIn('<p class="a1">1 and 2</p>'));
    }

    // ---- every number equals its source, one claim per number -------------------------------------------------

    public function test_the_number_of_services_is_the_number_of_services_in_compose(): void
    {
        $text = $this->read('compose.yaml');
        $block = explode("\nvolumes:", explode("\nservices:\n", $text)[1])[0];
        $expected = preg_match_all('/^  [a-z][a-z0-9-]*:\s*$/m', $block);

        $this->assertGreaterThan(0, $expected);
        $this->assertSame((string) $expected, $this->fact($this->html(), 'services'));
    }

    public function test_the_number_of_services_that_run_only_on_demand_is_the_number_of_profile_lines(): void
    {
        $this->assertSame((string) substr_count($this->read('compose.yaml'), "\n    profiles:"), $this->fact($this->html(), 'services_on_demand'));
    }

    public function test_the_number_of_powers_is_the_number_of_cases_of_the_enum(): void
    {
        $expected = preg_match_all('/^    case \w+ = /m', $this->read('app/Access/Power.php'));
        $html = $this->html();

        $this->assertSame((string) $expected, $this->fact($html, 'powers'));
        $this->assertSame((string) $expected, $this->fact($html, 'boundary_powers'));
    }

    public function test_the_versions_are_the_running_ones(): void
    {
        $html = $this->html();
        $lock = json_decode($this->read('composer.lock'), true);
        $version = fn (string $name) => ltrim(collect($lock['packages'])->firstWhere('name', $name)['version'], 'v');

        $this->assertSame(PHP_VERSION, $this->fact($html, 'php'));
        $this->assertSame($this->app->version(), $this->fact($html, 'laravel'));
        $this->assertSame($version('filament/filament'), $this->fact($html, 'filament'));
    }

    public function test_the_modules_are_the_directories_of_app_modules(): void
    {
        $expected = count(array_filter(scandir(app_path('Modules')), fn ($d) => $d[0] !== '.' && is_dir(app_path('Modules/'.$d))));

        $this->assertSame((string) $expected, $this->fact($this->html(), 'modules'));
    }

    public function test_the_counts_of_the_panel_are_the_panels_own(): void
    {
        $html = $this->html();
        $panel = Filament::getPanel('admin');

        $this->assertSame((string) count($panel->getPages()), $this->fact($html, 'panel_pages'));
        $this->assertSame((string) count($panel->getResources()), $this->fact($html, 'panel_resources'));
        $this->assertGreaterThan(0, count($panel->getPages()));
    }

    public function test_the_number_of_cards_is_the_number_of_card_files(): void
    {
        $expected = count(array_filter(scandir(base_path('docs/tasks')), fn ($f) => preg_match('/^[A-Z]-\d{2,}-.+\.md$/', $f)));

        $this->assertSame((string) $expected, $this->fact($this->html(), 'cards'));
    }

    public function test_the_number_of_decisions_is_the_number_of_adr_files(): void
    {
        $expected = count(array_filter(scandir(base_path('docs/decisions')), fn ($f) => preg_match('/^\d{4}-.+\.md$/', $f)));

        $this->assertSame((string) $expected, $this->fact($this->html(), 'decisions'));
    }

    public function test_the_number_of_check_rules_is_the_highest_rule_the_checker_names_and_has_no_gaps(): void
    {
        preg_match_all('/\brule (\d+)/i', $this->read('app/Support/Docs/TaskChecker.php'), $m);
        $named = array_unique(array_map('intval', $m[1]));

        $this->assertSame([], array_values(array_diff(range(1, max($named)), $named)), 'a gap in the numbering');
        $this->assertSame((string) max($named), $this->fact($this->html(), 'rules'), 'the page says how many rules the check holds');
    }

    public function test_the_number_of_outbound_places_is_a_grep_of_http_calls(): void
    {
        $out = [];
        exec('grep -rlE '.escapeshellarg('Http::').' '.escapeshellarg(app_path()).' --include=*.php', $out);
        $callers = array_filter($out, fn ($f) => ! str_contains($f, '/Support/Project/'));

        $this->assertGreaterThan(0, count($callers));
        $this->assertSame((string) count($callers), $this->fact($this->html(), 'outbound'));
    }

    public function test_every_outbound_place_is_named_on_the_page(): void
    {
        $blueprint = new Blueprint;
        $this->assertSame([], array_values(array_diff($blueprint->outboundCallers(), array_keys(HowItIsBuilt::OUTBOUND))), 'a new place that speaks to the network: say what it is for in HowItIsBuilt::OUTBOUND');
        $this->assertSame([], array_values(array_diff(array_keys(HowItIsBuilt::OUTBOUND), $blueprint->outboundCallers())), 'a place named on the page is gone from the code');
        $this->assertStringNotContainsString('data-outbound-known="no"', $this->html());
    }

    /**
     * P-685: the number is READ from `routes/console.php`, not written here. It used to be the literal '1', and
     * the second task the schedule ever got - the daily report - turned the guard red without anything being
     * wrong: the screen had already listed both. A number typed into a test ages silently; a number counted
     * from the file cannot.
     */
    public function test_every_scheduled_task_is_on_the_page_with_the_time_written_in_routes_console_and_the_shops_zone(): void
    {
        $console = $this->read('routes/console.php');
        preg_match_all("/Schedule::command\('([^']+)'\)->dailyAt\('(\d\d:\d\d)'\)/", $console, $m, PREG_SET_ORDER);
        $html = $this->html();

        $this->assertNotEmpty($m, 'the schedule holds at least one task, named with its hour');
        $this->assertSame((string) count($m), $this->fact($html, 'scheduled'));

        foreach ($m as [, $command, $time]) {
            $this->assertSame(
                $time.' · '.config('shop.timezone'),
                $this->fact($html, 'schedule_'.str_replace(':', '_', $command)),
                $command.' is on the page at the hour the file gives it',
            );
        }
    }

    public function test_the_number_of_agents_is_the_number_of_agent_files_and_each_agents_tools_are_its_own(): void
    {
        $html = $this->html();
        $files = glob(base_path('.claude/agents/*.md'));

        $this->assertSame((string) count($files), $this->fact($html, 'agents'));
        foreach ($files as $file) {
            preg_match('/^tools:\s*(.+)$/m', (string) file_get_contents($file), $t);
            $name = basename($file, '.md');
            $this->assertSame(1, preg_match('#data-agent="'.$name.'"[^>]*>\s*<td>.*?</td>\s*<td>.*?</td>\s*<td>'.preg_quote(trim($t[1]), '#').'</td>#s', $html), "the tools of {$name} are the ones of its file");
        }
    }

    public function test_the_legacy_connections_and_their_user_are_the_configuration(): void
    {
        $html = $this->html();
        $names = array_filter(array_keys(config('database.connections')), fn ($n) => str_starts_with($n, 'legacy_'));

        $this->assertSame((string) count($names), $this->fact($html, 'legacy_connections'));
        $this->assertSame('legacy_ro', $this->fact($html, 'legacy_user'));
        $this->assertSame('legacy_ro', $this->fact($html, 'boundary_legacy_users'));
        $this->assertSame('legacy', $this->fact($html, 'boundary_legacy_profile'), 'the legacy service is not started by default');
    }

    public function test_the_drivers_are_the_ones_configured_and_the_redis_sentence_follows_them(): void
    {
        config(['queue.default' => 'database', 'session.driver' => 'database', 'cache.default' => 'database']);
        $html = $this->html();
        $this->assertSame('database / database / database', $this->fact($html, 'drivers'));
        $this->assertStringContainsString('стоїть без роботи', $html);

        config(['session.driver' => 'redis']);
        $html = $this->html();
        $this->assertSame('database / redis / database', $this->fact($html, 'drivers'));
        $this->assertStringContainsString('справді працює', $html);
        $this->assertStringNotContainsString('стоїть без роботи', $html);
    }

    public function test_the_statuses_of_a_card_are_the_list_of_the_template(): void
    {
        preg_match('/^Статус:\s*(.+)$/m', $this->read('docs/tasks/TEMPLATE.md'), $m);

        $this->assertSame(implode(' → ', array_map('trim', explode('|', $m[1]))), $this->fact($this->html(), 'statuses'));
    }

    public function test_the_publication_order_is_the_block_of_claude_md_line_for_line(): void
    {
        $html = $this->html();
        $steps = $this->publicationFromClaudeMd();
        $items = preg_match_all('#<ol class="adm-arch-publication" data-publication>(.*?)</ol>#s', $html, $ol) ? preg_match_all('#<li>#', $ol[1][0]) : 0;

        $this->assertGreaterThan(1, count($steps));
        $this->assertSame(count($steps), $items);
        $this->assertSame((string) count($steps), $this->fact($html, 'publication'));
        $this->assertSame('git push origin main', end($steps), 'the push is the last step');
    }

    /** The block of the repository's CLAUDE.md that ends with the push, found by walking up from that line. */
    private function publicationFromClaudeMd(): array
    {
        $lines = explode("\n", $this->read('CLAUDE.md'));
        $push = array_search(true, array_map(fn ($l) => str_starts_with($l, 'git push origin main'), $lines), true);
        $this->assertNotFalse($push);
        $start = $push;
        while (! str_starts_with($lines[$start - 1], '```')) {
            $start--;
        }
        $out = [];
        for ($i = $start; $i <= $push; $i++) {
            if (trim($lines[$i]) !== '') {
                $out[] = trim(preg_split('/\s{2,}#/', $lines[$i])[0]);
            }
        }

        return $out;
    }

    public function test_the_boundary_facts_are_read_from_their_files(): void
    {
        $html = $this->html();
        $deny = count(json_decode($this->read('.claude/settings.json'), true)['permissions']['deny']);
        $secrets = count(array_filter(explode("\n", $this->read('.env.example')), function ($l) {
            return preg_match('/^[A-Z_]*(PASSWORD|SECRET|TOKEN|KEY)[A-Z_]*=(.+)$/', $l, $m) && ! in_array(trim($m[2], " \"'"), ['', 'null'], true);
        }));

        $this->assertSame((string) $deny, $this->fact($html, 'boundary_deny'));
        $this->assertSame((string) $secrets, $this->fact($html, 'boundary_secrets'));
        $this->assertSame(str_contains($this->read('.gitignore'), "\n.env\n") || str_starts_with($this->read('.gitignore'), ".env\n") ? 'так' : 'ні', $this->fact($html, 'boundary_env_ignored'));
        $this->assertSame(str_contains($this->read('CLAUDE.md'), 'git add -A') ? 'так' : 'ні', $this->fact($html, 'boundary_add_all'));
        $this->assertSame((string) count(glob(base_path('.claude/worktrees/*'), GLOB_ONLYDIR)), $this->fact($html, 'boundary_worktrees'));
        $this->assertSame(Route::has('dev-login') ? 'зареєстрований' : 'не зареєстрований', $this->fact($html, 'boundary_passwordless'));
        $this->assertSame('legacy-scout', $this->fact($html, 'boundary_readonly_agents'), 'the only agent without Write, Edit and Bash');
    }

    public function test_the_instruments_found_are_the_registered_ones_and_each_row_says_what_the_command_says_of_itself(): void
    {
        $html = $this->html();
        $registered = Artisan::all();
        $names = array_column((new HowItIsBuilt)->instruments(), 'command');

        $this->assertSame((string) count(array_filter($names, fn ($n) => isset($registered[$n]))), $this->fact($html, 'instruments_found'));
        $this->assertSame(count($names), count(array_filter($names, fn ($n) => isset($registered[$n]))), 'every instrument the page names exists');
        foreach ($names as $name) {
            $this->assertStringContainsString($registered[$name]->getDescription(), $html, "{$name} is described by itself");
        }
    }

    public function test_the_number_of_boundaries_is_the_number_the_page_draws(): void
    {
        $html = $this->html();

        $this->assertSame((string) preg_match_all('/data-boundary="/', $html), $this->fact($html, 'boundaries'));
    }

    // ---- a changed source changes the page ----------------------------------------------------------------------

    public function test_one_more_service_in_compose_is_one_more_on_the_page_and_a_named_gap(): void
    {
        $before = (int) $this->fact($this->html(), 'services');

        $root = $this->copyOfRoot();
        file_put_contents($root.'/compose.yaml', str_replace("\nvolumes:", "\n  zz-probe:\n    image: busybox\n    profiles: [\"probe\"]\n\nvolumes:", file_get_contents($root.'/compose.yaml')));
        $html = $this->pageOver($root);

        $this->assertSame((string) ($before + 1), $this->fact($html, 'services'));
        $this->assertSame((string) (((int) $this->fact($this->pageOverOriginal(), 'services_on_demand')) + 1), $this->fact($html, 'services_on_demand'));
        $this->assertStringContainsString('data-service="zz-probe"', $html);
        $this->assertStringContainsString('data-service-role="missing"', $html, 'a service the page has not described says so');
        $this->assertStringContainsString('профіль probe', $html);
    }

    private function pageOverOriginal(): string
    {
        $this->app->forgetInstance(Blueprint::class);

        return $this->html();
    }

    public function test_one_more_decision_and_one_more_card_move_their_numbers(): void
    {
        $root = $this->copyOfRoot();
        $this->assertSame((string) count(glob($root.'/docs/decisions/[0-9]*.md')), $this->fact($this->pageOver($root), 'decisions'));

        file_put_contents($root.'/docs/decisions/9999-probe.md', "# ADR 9999: probe\n");
        file_put_contents($root.'/docs/tasks/P-901-first.md', "# P-901: first\n");
        file_put_contents($root.'/docs/tasks/P-902-second.md', "# P-902: second\n");
        $html = $this->pageOver($root);

        $this->assertSame((string) count(glob($root.'/docs/decisions/[0-9]*.md')), $this->fact($html, 'decisions'));
        $this->assertSame('2', $this->fact($html, 'cards'));
    }

    public function test_one_more_agent_and_one_more_line_of_the_publication_order_move_the_page(): void
    {
        $root = $this->copyOfRoot();
        file_put_contents($root.'/.claude/agents/zz-probe.md', "---\nname: zz-probe\ndescription: x\ntools: Read\nmodel: sonnet\n---\n");
        $original = (int) $this->fact($this->pageOverOriginal(), 'agents');
        $html = $this->pageOver($root);

        $this->assertSame((string) ($original + 1), $this->fact($html, 'agents'));
        $this->assertStringContainsString('data-agent="zz-probe"', $html);

        // The shell alone is enough to change files: an agent with Read and Bash is NOT read-only, one with Read and Grep is.
        file_put_contents($root.'/.claude/agents/zz-shell.md', "---\nname: zz-shell\ndescription: x\ntools: Read, Grep, Bash\nmodel: sonnet\n---\n");
        file_put_contents($root.'/.claude/agents/zz-reader.md', "---\nname: zz-reader\ndescription: x\ntools: Read, Grep\nmodel: sonnet\n---\n");
        $html = $this->pageOver($root);
        $this->assertMatchesRegularExpression('/data-agent="zz-shell" data-agent-writes="yes"/', $html);
        $this->assertMatchesRegularExpression('/data-agent="zz-reader" data-agent-writes="no"/', $html);
        $this->assertStringContainsString('legacy-scout, zz-probe, zz-reader', $this->fact($html, 'boundary_readonly_agents'));

        file_put_contents($root.'/CLAUDE.md', "```\none\ntwo  # a note\ngit push origin main\n```\n");
        $html = $this->pageOver($root);
        $this->assertSame('3', $this->fact($html, 'publication'));
        $this->assertStringContainsString('a note', $html);
    }

    public function test_a_missing_publication_block_is_said_not_made_up(): void
    {
        $root = $this->copyOfRoot();
        file_put_contents($root.'/CLAUDE.md', "no fence here\n");
        $html = $this->pageOver($root);

        $this->assertStringContainsString('data-publication-missing', $html);
        $this->assertSame('0', $this->fact($html, 'publication'));
    }

    // ---- the three levels, the legends, the boundaries -----------------------------------------------------------------

    public function test_three_levels_are_on_the_page_in_order_and_numbered_by_the_loop_not_typed(): void
    {
        $html = $this->html();

        preg_match_all('/data-level="(\w+)"/', $html, $levels);
        $this->assertSame(['overview', 'containers', 'flows'], $levels[1]);
        preg_match_all('#adm-arch-level">Рівень (\d+)#u', $html, $n);
        $this->assertSame(['1', '2', '3'], $n[1]);
        $this->assertGreaterThanOrEqual(8, preg_match_all('/data-layer="/', $html), 'every layer is on the first level');
    }

    public function test_every_section_that_draws_an_arrow_has_a_legend(): void
    {
        $html = $this->html();
        preg_match_all('#<section.*?</section>#s', $html, $sections);

        $withArrows = 0;
        foreach ($sections[0] as $section) {
            if (str_contains($section, 'adm-arch-arrow ')) {
                $withArrows++;
                $this->assertStringContainsString('data-legend=', $section, 'a section with arrows has a legend');
            }
        }
        $this->assertGreaterThanOrEqual(3, $withArrows, 'containers, flows, boundaries draw arrows');
        foreach (array_keys(HowItIsBuilt::ARROW_KINDS) as $kind) {
            $this->assertStringContainsString('adm-arch-arrow-'.$kind, preg_replace('#^.*data-legend="containers"#s', '', $html), "the legend explains the arrow kind {$kind}");
        }
    }

    public function test_the_five_boundaries_are_named_and_each_says_what_crosses_and_what_is_forbidden(): void
    {
        $html = $this->html();

        preg_match_all('/data-boundary="(\w+)"/', $html, $keys);
        $this->assertSame(['browser', 'legacy', 'agent', 'tree', 'origin'], $keys[1]);
        preg_match_all('#<article class="adm-arch-boundary".*?</article>#s', $html, $articles);
        $this->assertCount(5, $articles[0]);
        foreach ($articles[0] as $article) {
            foreach (['data-crosses', 'data-forbidden', 'data-held'] as $marker) {
                $this->assertSame(1, preg_match('/'.$marker.'>\s*([^<]{40,})</', $article), "{$marker} has a sentence");
            }
        }
        $this->assertStringContainsString('legacy-scout', $this->fact($html, 'boundary_readonly_agents'));
        $this->assertStringNotContainsString('data-ref-found="no"', $html, 'a pointer to an ADR or a card that is not there');
    }

    public function test_every_flow_step_that_crosses_a_boundary_points_at_one_that_exists(): void
    {
        $html = $this->html();
        preg_match_all('/data-cross="(\w+)"/', $html, $crosses);

        $this->assertNotEmpty($crosses[1]);
        foreach (array_unique($crosses[1]) as $key) {
            $this->assertStringContainsString('data-boundary="'.$key.'"', $html);
        }
        preg_match_all('/data-flow="(\w+)"/', $html, $flows);
        $this->assertGreaterThanOrEqual(3, count($flows[1]), 'at least the buyer, the night load and the life of a card');
    }

    public function test_every_service_has_a_role_and_every_arrow_has_two_real_ends(): void
    {
        $names = array_column((new Blueprint)->services(), 'name');
        $ends = array_merge($names, array_keys(HowItIsBuilt::OUTSIDE));

        $this->assertEqualsCanonicalizing($names, array_keys(HowItIsBuilt::SERVICE_ROLES), 'a service of compose.yaml with no sentence on the page, or a sentence for a removed service');
        foreach (HowItIsBuilt::EDGES as $edge) {
            $this->assertContains($edge['from'], $ends);
            $this->assertContains($edge['to'], $ends);
            $this->assertArrayHasKey($edge['kind'], HowItIsBuilt::ARROW_KINDS);
        }
        $this->assertStringNotContainsString('data-service-role="missing"', $this->html());
    }

    public function test_every_pointer_carries_the_title_read_from_its_file_even_when_the_title_has_the_letter_that_holds_a_nel_byte(): void
    {
        $html = $this->html();
        preg_match_all('#data-ref="([^"]+)" data-ref-found="yes"><code>[^<]+</code>\s*([^<]*)<#u', $html, $m, PREG_SET_ORDER);

        $this->assertNotEmpty($m);
        foreach ($m as [, $id, $title]) {
            $this->assertNotSame('', trim($title), "the pointer {$id} has no title");
        }

        // The Cyrillic letter "х" is the bytes D1 85, and 85 is a line break to a pattern with no /u: splitting lines
        // with \R cut the title in half and the title came out empty. It did so for four of the nine pointers.
        $root = $this->copyOfRoot();
        file_put_contents($root.'/docs/decisions/9999-probe.md', "# ADR 9999: хліб і хмари\n\ntext\n");
        $this->assertSame('хліб і хмари', (new Blueprint($root))->reference('9999')['title']);
    }

    // ---- what is not there ----------------------------------------------------------------------------------------

    public function test_the_absences_name_at_least_four_things_with_reasons_and_they_are_really_absent(): void
    {
        $html = $this->html();

        preg_match_all('#<article[^>]*data-absence="(\w+)" data-absence-state="(\w+)">(.*?)</article>#s', $html, $m, PREG_SET_ORDER);
        $this->assertGreaterThanOrEqual(4, count($m));
        $this->assertEqualsCanonicalizing(['ci', 'monitoring', 'webhook', 'payments', 'sms'], array_column($m, 1));
        foreach ($m as [, $key, $state, $body]) {
            $this->assertSame('absent', $state, "{$key} was found in the project: the paragraph is out of date");
            $this->assertSame(1, preg_match('/data-why>\s*([^<]{80,})</', $body), "{$key} has a reason");
            $this->assertStringContainsString('data-ref="', $body, "{$key} points at where it was decided");
        }
        $this->assertStringNotContainsString('data-stale', $html);
    }

    public function test_each_probe_fires_when_the_thing_appears(): void
    {
        // CI: a workflow directory.
        $root = $this->copyOfRoot();
        mkdir($root.'/.github/workflows', 0777, true);
        $html = $this->pageOver($root);
        $this->assertMatchesRegularExpression('/data-absence="ci" data-absence-state="present"/', $html);
        $this->assertStringContainsString('Цей абзац застарів: знайдено .github/workflows', $html);

        // Monitoring and payments and SMS: a package in the lock file, a service in compose.
        $lock = json_decode(file_get_contents($root.'/composer.lock'), true);
        $lock['packages'][] = ['name' => 'sentry/sentry-laravel', 'version' => '1.0.0'];
        $lock['packages'][] = ['name' => 'stripe/stripe-php', 'version' => '1.0.0'];
        $lock['packages'][] = ['name' => 'twilio/sdk', 'version' => '1.0.0'];
        file_put_contents($root.'/composer.lock', json_encode($lock));
        $html = $this->pageOver($root);
        foreach (['monitoring', 'payments', 'sms'] as $key) {
            $this->assertMatchesRegularExpression('/data-absence="'.$key.'" data-absence-state="present"/', $html, "{$key} probe");
        }
        $this->assertMatchesRegularExpression('/data-absence="webhook" data-absence-state="absent"/', $html, 'the webhook probe did not fire on a package: it looks at routes');

        // Webhook and payment routes.
        Route::get('inbound/webhook/carrier', fn () => 'x');
        Route::get('checkout/pay/liqpay', fn () => 'x');
        $html = $this->pageOver($root);
        $this->assertMatchesRegularExpression('/data-absence="webhook" data-absence-state="present"/', $html);
        $this->assertStringContainsString('inbound/webhook/carrier', $html);
        $this->assertStringContainsString('checkout/pay/liqpay', $html);
    }

    public function test_the_ordinary_routes_do_not_set_the_payment_probe_off(): void
    {
        $this->assertSame([], (new Blueprint)->presences()['payments'], 'a route like the deposit or the checkout is not a payment');
    }

    // ---- the page writes nothing ------------------------------------------------------------------------------------

    public function test_the_page_has_no_action_form_or_button_and_its_sources_write_nothing(): void
    {
        $writes = ['DB::', '->save(', '->update(', '->delete(', '::create(', 'file_put_contents', 'unlink(', 'insert(', 'Storage::put', 'fopen(', 'mkdir(', 'touch(', 'Notification::', 'wire:click'];
        $sources = array_merge($this->templates(), [app_path('Filament/Pages/HowItIsBuilt.php'), app_path('Support/Project/Blueprint.php')]);
        foreach ($sources as $file) {
            $code = (string) file_get_contents($file);
            $code = (string) preg_replace('!/\*.*?\*/!s', '', $code);
            foreach ($writes as $needle) {
                $this->assertStringNotContainsString($needle, $code, basename($file)." contains {$needle}");
            }
        }

        foreach ([app_path('Filament/Pages/HowItIsBuilt.php'), ...$this->templates()] as $file) {
            $this->assertStringNotContainsString('Http::', (string) file_get_contents($file), 'the page itself speaks to no one');
        }

        $html = $this->html();
        foreach (['<form', '<button', 'wire:click', 'wire:submit'] as $needle) {
            $this->assertStringNotContainsString($needle, preg_replace('#<(aside|nav|header)\b.*?</\1>#s', '', $html), "the page body has {$needle}");
        }
    }

    public function test_opening_the_page_issues_no_write_statement(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->get(HowItIsBuilt::getUrl())->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        DB::select('select 1');
        $this->actingAs($owner)->get(HowItIsBuilt::getUrl())->assertOk();
        $statements = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertNotEmpty($statements, 'the log works: it holds at least the control query');
        $this->assertSame([], array_values(array_filter($statements, fn ($q) => preg_match('/^\s*(insert|update|delete|replace|alter|drop|create|truncate)\b/i', $q))));
    }

    // ---- colours: none of our own ------------------------------------------------------------------------------------

    private function css(): string
    {
        return (string) preg_replace('!/\*.*?\*/!s', '', (string) file_get_contents(resource_path('css/filament/how-it-is-built.css')));
    }

    /** Literals of colour in a stylesheet: hexadecimal, a colour function, a colour name. Gradients and mixes of variables are not. */
    private function literalColours(string $css): int
    {
        $n = preg_match_all('/#[0-9a-fA-F]{3,8}\b/', $css);
        $n += preg_match_all('/\b(?:rgb|rgba|hsl|hsla|hwb|lab|lch|oklab|oklch)\s*\(/i', $css);
        $names = 'white|black|red|green|blue|yellow|orange|purple|pink|brown|gray|grey|silver|gold|navy|teal|maroon|olive|lime|aqua|fuchsia|cyan|magenta|beige|ivory|tan|crimson|coral|salmon|khaki|indigo|violet';
        $n += preg_match_all('/(?<![\w-])(?:'.$names.')(?![\w-])/i', $css);

        return $n;
    }

    public function test_the_stylesheet_has_not_one_literal_colour(): void
    {
        $this->assertSame(0, $this->literalColours($this->css()));
    }

    public function test_the_literal_reader_catches_what_it_is_there_for(): void
    {
        $this->assertSame(1, $this->literalColours('a{color:#fff}'));
        $this->assertSame(1, $this->literalColours('a{color:rgb(1 2 3)}'));
        $this->assertSame(1, $this->literalColours('a{color:white}'));
        $this->assertSame(0, $this->literalColours('a{color:var(--gray-50);background:color-mix(in srgb, var(--gray-500) 8%, transparent)}'));
    }

    public function test_every_colour_variable_is_written_once_per_theme_and_the_rules_read_only_those(): void
    {
        $css = $this->css();
        preg_match('/:root\s*\{([^}]*)\}/', $css, $light);
        preg_match('/\.dark\s*\{([^}]*)\}/', $css, $dark);
        preg_match_all('/(--adm-arch-[\w-]+)\s*:/', $light[1], $l);
        preg_match_all('/(--adm-arch-[\w-]+)\s*:/', $dark[1], $d);

        $this->assertNotEmpty($l[1]);
        $this->assertEqualsCanonicalizing($l[1], $d[1], 'a variable written for one theme only');
        preg_match_all('/(?:^|;|\{)\s*(?:color|background|background-color)\s*:\s*([^;}]+)/', preg_replace('/(:root|\.dark)\s*\{[^}]*\}/', '', $css), $paints);
        foreach ($paints[1] as $value) {
            $this->assertMatchesRegularExpression('/^\s*var\(--adm-arch-[\w-]+\)\s*$/', $value, 'a rule paints with something that is not a per-theme variable of ours');
        }
    }

    // ---- P-400: two kinds of run ----------------------------------------------------------------------------

    public function test_the_page_names_two_kinds_of_run_and_each_says_what_it_does_not_prove(): void
    {
        $html = $this->html();

        $this->assertSame(2, preg_match_all('/data-run-kind="(fast|browser)"/', $html));
        $this->assertSame(2, preg_match_all('#<td data-run-cannot>\s*([^<]{40,})</td>#u', $html), 'both kinds say what they do not prove');
        $this->assertStringContainsString('не входить у перший', $html, 'the browser run is outside the ordinary one');
        $this->assertStringContainsString('знімок і твердження про видимість', $html, 'for display the proof is a screenshot and a statement of visibility');
        $this->assertStringContainsString('не «екран цілий»', $html);
    }

    public function test_the_lesson_the_finding_the_price_and_the_rule_are_on_the_page_not_only_the_tool(): void
    {
        $html = $this->html();

        foreach (['class', 'history', 'finding', 'price', 'rule'] as $part) {
            $this->assertSame(1, preg_match('#data-run-lesson="'.$part.'">(?:<strong>)?\s*([^<]{60,})#u', $html), "the lesson has its part {$part}");
        }
        $this->assertSame(1, preg_match('#data-ref="P-398" data-ref-found="yes"#', $html), 'the first finding of the eye is named and found');
        $this->assertStringContainsString('2026-10-20', $html, 'the measured figures carry the date');
        $this->assertStringContainsString('швидка збірка зробити неспроможна', $html);
    }

    public function test_the_count_of_browser_scenario_files_is_the_directory_and_chrome_has_its_edge(): void
    {
        $html = $this->html();

        $this->assertSame((string) count(glob(base_path('tests/Browser/*Test.php'))), $this->fact($html, 'browser_files'));
        $this->assertSame(1, preg_match('/data-edge-from="chrome" data-edge-to="app"/', $html));
    }

    public function test_the_stylesheet_is_registered_and_its_file_is_the_one_on_disk(): void
    {
        $ids = collect(FilamentAsset::getStyles())->map(fn ($s) => $s->getId())->all();

        $this->assertContains('how-it-is-built', $ids);
        $this->assertFileExists(resource_path('css/filament/how-it-is-built.css'));
        $this->assertStringContainsString('adm-arch', $this->css());
    }
}
