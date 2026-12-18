<?php

namespace Tests\Feature\Admin;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Filament\Pages\Development;
use App\Filament\Pages\HowItIsBuilt;
use App\Filament\Pages\NewProjectInstruction;
use App\Models\User;
use App\Support\Project\NewProjectGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * docs/tasks/P-383: the page "Інструкція нового проекту" READS docs/architecture/new-project-structure.md.
 *
 * What these tests hold: (1) the text on the page is the file, read per request, and nothing of it lives in code;
 * (2) the snapshot date is taken from the file, and the three states are three; (3) each live figure equals an
 * independent reading of its source (another route than the reader takes: `scandir`, `file()`, the registry); (4) the
 * template holds no digit and the stylesheet no colour of ours. Every guard has a test that makes it fire.
 */
class NewProjectInstructionTest extends TestCase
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

    private function rrmdir(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $f) {
            is_dir("{$dir}/{$f}") ? $this->rrmdir("{$dir}/{$f}") : unlink("{$dir}/{$f}");
        }
        rmdir($dir);
    }

    private function owner(): User
    {
        return User::factory()->fullAccess()->create();
    }

    private function html(): string
    {
        return html_entity_decode($this->actingAs($this->owner())->get(NewProjectInstruction::getUrl())->assertOk()->getContent(), ENT_QUOTES);
    }

    /** A root with an empty docs/tasks and, when given, the document; the guide of the page is pointed at it. */
    private function rootWith(?string $document): string
    {
        $this->tmp = sys_get_temp_dir().'/p383-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/docs/architecture', 0777, true);
        mkdir($this->tmp.'/docs/tasks', 0777, true);
        if ($document !== null) {
            file_put_contents($this->tmp.'/'.NewProjectGuide::DOCUMENT, $document);
        }
        $this->app->instance(NewProjectGuide::class, new NewProjectGuide(null, $this->tmp));

        return $this->tmp;
    }

    private function value(string $html, string $key, string $cell): ?string
    {
        if (! preg_match('#data-figure="'.preg_quote($key, '#').'">.*?data-figure-'.$cell.'>(.*?)</span>\s*(?:<span data-figure|</div>)#s', $html, $m)) {
            return null;
        }

        return trim(preg_replace('/\s+/', ' ', strip_tags($m[1])));
    }

    // ---- where the page stands and who opens it -------------------------------------------------------------

    public function test_it_opens_over_real_http_in_the_group_project_after_its_neighbour(): void
    {
        $html = $this->html();

        $this->assertStringContainsString('data-new-project', $html);
        $this->assertStringContainsString('Інструкція нового проекту', $html);
        // P-673: the group is a method now (a property cannot call `__()`), asked in the language the
        // panel gives a member of staff who has chosen none.
        $group = function (string $page): string {
            $previous = app()->getLocale();
            app()->setLocale((string) config('locales.default'));

            try {
                return (string) $page::getNavigationGroup();
            } finally {
                app()->setLocale($previous);
            }
        };
        $sort = fn (string $page) => (new \ReflectionProperty($page, 'navigationSort'))->getValue();
        $this->assertSame('Проєкт', $group(NewProjectInstruction::class));
        $this->assertSame($group(Development::class), $group(NewProjectInstruction::class));
        $this->assertGreaterThan($sort(HowItIsBuilt::class), $sort(NewProjectInstruction::class), 'after the neighbour in the menu');
        $this->assertSame(1, preg_match('#fi-sidebar-group[^>]*>.*?Проєкт.*?Як влаштований проєкт.*?Інструкція нового проекту#s', $html), 'the entry sits in the group, after the neighbour');
    }

    public function test_access_is_the_power_of_development_and_nothing_else(): void
    {
        $manager = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Менеджер', [Power::Clients, Power::Orders, Power::Rental, Power::Deposits, Power::Fleet, Power::Setup, Power::Catalogue])->code]);
        $this->actingAs($manager)->get(NewProjectInstruction::getUrl())->assertForbidden();

        $developer = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Розробник', [Power::Development])->code]);
        $this->actingAs($developer)->get(NewProjectInstruction::getUrl())->assertOk();

        foreach ([$manager, $developer, $this->owner()] as $user) {
            $this->actingAs($user);
            $this->assertSame(Development::canAccess(), NewProjectInstruction::canAccess(), 'the same people as Розробка');
        }
    }

    // ---- the text is the file ---------------------------------------------------------------------------------

    public function test_the_text_is_the_file_read_on_every_request(): void
    {
        $root = $this->rootWith("# Перша редакція\n\nУнікальне речення про зебру. Знімок 2031-02-03.\n");
        $this->assertStringContainsString('Унікальне речення про зебру.', $this->html());

        file_put_contents($root.'/'.NewProjectGuide::DOCUMENT, "# Друга редакція\n\nІнше речення про жирафу. Знімок 2031-02-03.\n");
        $second = $this->html();
        $this->assertStringContainsString('Інше речення про жирафу.', $second);
        $this->assertStringNotContainsString('зебру', $second, 'no cache: the earlier text is gone');
    }

    public function test_the_real_document_is_on_the_page(): void
    {
        $real = (string) file_get_contents(base_path(NewProjectGuide::DOCUMENT));
        $heading = trim(ltrim((string) strtok($real, "\n"), '# '));
        $this->assertNotSame('', $heading);

        $this->assertStringContainsString(htmlspecialchars_decode(e($heading), ENT_QUOTES), $this->html());
        $this->assertSame(1, preg_match('#<ol>.*?<li>#s', $this->html()), 'the numbered steps of the document are a real list');
    }

    public function test_the_document_is_rendered_escaped(): void
    {
        // `<script>` would prove nothing: the GFM extension of the converter escapes that tag by itself, so a span carries the probe.
        $this->rootWith("# Заголовок\n\n<span class=\"evilmark\">raw</span>\n\n[x](javascript:alert(1)) знімок 2031-02-03\n");

        $html = $this->actingAs($this->owner())->get(NewProjectInstruction::getUrl())->assertOk()->getContent();
        $this->assertStringNotContainsString('<span class="evilmark">', $html, 'html in the document is escaped');
        $this->assertStringContainsString('&lt;span class="evilmark"&gt;', $html, 'and shown as text, not dropped');
        $this->assertStringNotContainsString('href="javascript:', $html, 'an unsafe link is not made');
    }

    public function test_no_sentence_of_the_instruction_is_in_code_templates_or_translations(): void
    {
        $words = fn (string $text) => preg_split('/\s+/u', trim(preg_replace('/[`*#|>]/u', ' ', $text)), -1, PREG_SPLIT_NO_EMPTY);
        $prose = implode(' ', array_filter(
            array_map('trim', file(base_path(NewProjectGuide::DOCUMENT)) ?: []),
            fn (string $l) => ! str_starts_with($l, '|') && ! str_starts_with($l, '```') && mb_strlen($l) >= 30,
        ));
        $doc = $words($prose);
        $this->assertGreaterThan(300, count($doc), 'the document has prose to compare');

        $corpus = '';
        foreach (['app', 'resources', 'lang'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (preg_match('/\.(php|css|json)$/', $f->getFilename())) {
                    $corpus .= ' '.implode(' ', $words((string) file_get_contents($f->getPathname())));
                }
            }
        }
        $this->assertNotSame('', $corpus);

        // Every run of seven words, stepping by three: a copied span of nine words or more cannot slip between the steps.
        for ($i = 0; $i + 7 <= count($doc); $i += 3) {
            $run = implode(' ', array_slice($doc, $i, 7));
            $this->assertStringNotContainsString($run, $corpus, "seven words of the document are copied into code, a template or a translation: {$run}");
        }
    }

    // ---- the snapshot date: from the document, in three states ------------------------------------------------

    public function test_the_date_is_the_one_the_document_names_not_a_typed_one(): void
    {
        $this->rootWith("Числа — знімок 2031-02-03.\n\nЗнімок 2031-02-03.\n");
        $html = $this->html();

        $this->assertStringContainsString('data-state="full"', $html);
        $this->assertStringContainsString('Знімок документа: 2031-02-03.', $html);
        $this->assertStringContainsString('станом на 2031-02-03', $html);
    }

    public function test_two_dates_that_disagree_are_not_picked_between(): void
    {
        $this->rootWith("Числа — знімок 2031-02-03.\n\nЗнімок 2031-02-04.\n\n| `CLAUDE.md` | 5 рядків |\n");
        $html = $this->html();

        $this->assertStringContainsString('data-state="no-snapshot"', $html);
        $this->assertStringContainsString('різні дати знімка (2031-02-03, 2031-02-04)', $html);
        $this->assertStringContainsString('порівнювати нема з чим', $html);
        $this->assertStringNotContainsString('Знімок документа:', $html);
    }

    public function test_a_date_that_is_not_a_calendar_date_is_not_a_date(): void
    {
        $this->rootWith("Числа — знімок 2031-13-45.\n");

        $this->assertStringContainsString('Дати знімка в документі не знайдено, порівнювати нема з чим.', $this->html());
    }

    // ---- the three states ---------------------------------------------------------------------------------------

    public function test_without_the_document_the_page_says_so_in_words(): void
    {
        $this->rootWith(null);
        $html = $this->html();

        $this->assertStringContainsString('data-state="no-document"', $html);
        $this->assertStringContainsString('Документа немає.', $html);
        $this->assertStringContainsString(NewProjectGuide::DOCUMENT, $html);
        $this->assertStringNotContainsString('data-figure=', $html, 'nothing is compared with a file that is not there');
    }

    public function test_without_a_snapshot_the_live_figures_show_and_the_comparison_is_named_impossible(): void
    {
        $this->rootWith("# Без дати\n\n| `CLAUDE.md` | 5 рядків |\n");
        $html = $this->html();

        $this->assertStringContainsString('data-state="no-snapshot"', $html);
        $this->assertStringContainsString('Дати знімка в документі не знайдено, порівнювати нема з чим.', $html);
        $this->assertSame('порівняння неможливе', $this->value($html, 'claude-lines', 'snapshot'));
        $this->assertSame((string) count(file(base_path('CLAUDE.md'))), $this->value($html, 'claude-lines', 'live'), 'the live figure is shown');
        $this->assertSame('', $this->value($html, 'claude-lines', 'diff'), 'no difference, and above all no nought');
        $this->assertStringNotContainsString('збігається', $html);
    }

    public function test_with_a_snapshot_each_figure_is_signed_and_the_difference_is_the_difference(): void
    {
        $live = count(file(base_path('CLAUDE.md')));
        $this->rootWith("Знімок 2031-02-03.\n\n| `CLAUDE.md` | {$live} рядків |\n| `docs/decisions` | 9999 ADR |\n");
        $html = $this->html();

        $this->assertSame('збігається', $this->value($html, 'claude-lines', 'diff'), 'equal figures: equal is said');
        $this->assertSame((string) $live, $this->value($html, 'claude-lines', 'snapshot'));
        $this->assertSame('9999', $this->value($html, 'decisions', 'snapshot'));
        $actual = count(glob(base_path('docs/decisions/[0-9][0-9][0-9][0-9]-*.md')));
        $this->assertSame('−'.(9999 - $actual), $this->value($html, 'decisions', 'diff'));
        $this->assertSame('у документі не знайдено', $this->value($html, 'cards', 'snapshot'), 'a figure the document does not print is not invented');
        $this->assertSame('', $this->value($html, 'cards', 'diff'));
    }

    /**
     * P-645: the three patterns that read a figure out of a sentence used to insist on ONE spelling, and a
     * document written correctly fell out of the comparison without saying so.
     *
     * Ukrainian asks for «рядки» after a number ending in 2, 3 or 4 and «рядків» otherwise, so «864 рядки»
     * is the right form and the old pattern did not match it; the only way to keep the page comparing was to
     * write the figure ungrammatically. The same for a figure wrapped in `**…**`. Both failures are SILENT -
     * `snapshot = null` reads as «the document says nothing about this», which is exactly what the class's
     * own docblock warns against.
     *
     * @return array<string, array{string, string, string}> name => [key, the sentence, the figure expected]
     */
    public static function spellings(): array
    {
        return [
            'lines in the genitive' => ['claude-lines', '| `CLAUDE.md` | 1263 рядків |', '1263'],
            'lines in the nominative' => ['claude-lines', '| `CLAUDE.md` | 1263 рядки |', '1263'],
            'lines in bold' => ['claude-lines', '| `CLAUDE.md` | **1263** рядки |', '1263'],
            'the checker, genitive' => ['checker-lines', '`TaskChecker` — **864 рядків**', '864'],
            'the checker, nominative' => ['checker-lines', '`TaskChecker` — **864 рядки**', '864'],
            'the checker, unbolded' => ['checker-lines', '`TaskChecker` — 864 рядки', '864'],
            'the classes, bare' => ['tool-classes', 'З 30 класів приладів `Modules` згадують', '30'],
            'the classes, in bold' => ['tool-classes', 'З **30** класів приладів `Modules` згадують', '30'],
        ];
    }

    #[DataProvider('spellings')]
    public function test_a_figure_is_found_whichever_way_the_sentence_is_written(string $key, string $sentence, string $figure): void
    {
        $this->rootWith("Знімок 2031-02-03.\n\n{$sentence}\n");

        $this->assertSame($figure, $this->value($this->html(), $key, 'snapshot'));
    }

    public function test_the_real_document_gives_a_figure_for_each_thing_the_page_compares(): void
    {
        $guide = new NewProjectGuide;
        $reading = $guide->reading();
        $this->assertSame('full', $reading['state'], 'the real document names exactly one date of snapshot (both places agree)');
        $this->assertCount(1, $reading['dates']);

        $snap = collect($guide->figures($reading['text']))->mapWithKeys(fn ($f) => [$f['key'] => $f['snapshot']]);
        foreach (['docs-classes', 'other-classes', 'tool-classes', 'checker-lines', 'tools-scripts', 'browser-files', 'agents', 'claude-lines', 'decisions', 'architecture', 'cards', 'migration-docs'] as $key) {
            $this->assertNotNull($snap[$key], "the document's figure for {$key} is found; if it is null the document was reworded and the page can no longer compare it");
        }
    }

    // ---- live figures equal their sources: one claim per number ---------------------------------------------------

    /** @return array<string, array{string, \Closure}> key => independent reading of its source */
    public static function sources(): array
    {
        $php = fn (string $dir) => count(array_filter(scandir(base_path($dir)), fn ($f) => str_ends_with($f, '.php')));
        $dirs = ['app/Support/Docs', 'app/Support/Project', 'app/Support/Deps', 'app/Support/Migrations'];

        return [
            'docs-classes' => ['docs-classes', fn () => $php('app/Support/Docs')],
            'other-classes' => ['other-classes', fn () => $php('app/Support/Project') + $php('app/Support/Deps') + $php('app/Support/Migrations')],
            'tool-classes' => ['tool-classes', fn () => array_sum(array_map($php, $dirs))],
            'modules-mentions' => ['modules-mentions', function () use ($dirs) {
                $n = 0;
                foreach ($dirs as $d) {
                    foreach (glob(base_path($d.'/*.php')) as $f) {
                        $n += substr_count(file_get_contents($f), 'Modules') > 0 ? 1 : 0;
                    }
                }

                return $n;
            }],
            'checker-lines' => ['checker-lines', fn () => count(file(base_path('app/Support/Docs/TaskChecker.php')))],
            // P-401 put a DIRECTORY in tools/ (tools/screen-tour/), and a directory is not a script:
            // the page counts files only, so this independent count has to as well. Until that card
            // there were no directories there and scandir() happened to agree.
            'tools-scripts' => ['tools-scripts', fn () => count(array_filter(
                array_diff(scandir(base_path('tools')), ['.', '..', 'logo.py']),
                fn (string $f) => is_file(base_path('tools/'.$f)),
            ))],
            'tools-all' => ['tools-all', fn () => count(array_filter(
                array_diff(scandir(base_path('tools')), ['.', '..']),
                fn (string $f) => is_file(base_path('tools/'.$f)),
            ))],
            'browser-files' => ['browser-files', fn () => count(preg_grep('/Test\.php$/', scandir(base_path('tests/Browser'))))],
            'agents' => ['agents', fn () => count(glob(base_path('.claude/agents/*.md')))],
            'claude-lines' => ['claude-lines', fn () => count(file(base_path('CLAUDE.md')))],
            'decisions' => ['decisions', fn () => count(preg_grep('/^\d{4}-.*\.md$/', scandir(base_path('docs/decisions'))))],
            'architecture' => ['architecture', fn () => count(preg_grep('/\.md$/', scandir(base_path('docs/architecture'))))],
            'cards' => ['cards', fn () => count(preg_grep('/^[A-Z]+-\d+.*\.md$/', scandir(base_path('docs/tasks'))))],
            'migration-docs' => ['migration-docs', fn () => count(preg_grep('/\.md$/', scandir(base_path('docs/migration'))))],
            'parity-files' => ['parity-files', fn () => count(preg_grep('/\.php$/', scandir(base_path('app/Modules/Sites/Parity'))))],
            'app-commands' => ['app-commands', fn () => count(array_filter(array_keys(Artisan::all()), fn ($name) => str_starts_with(get_class(Artisan::all()[$name]), 'App\\')))],
            'admin-styles' => ['admin-styles', fn () => count(glob(resource_path('css/filament/*.css'))) + count(glob(resource_path('css/filament/*/*.css')))],
        ];
    }

    #[DataProvider('sources')]
    public function test_a_live_figure_equals_its_source(string $key, \Closure $independent): void
    {
        $html = $this->html();

        $this->assertSame((string) $independent(), $this->value($html, $key, 'live'), "the figure {$key}");
    }

    public function test_every_figure_the_page_prints_has_a_test_above(): void
    {
        $printed = collect((new NewProjectGuide)->figures(null))->pluck('key')->sort()->values()->all();
        $tested = array_keys(self::sources());
        sort($tested);

        $this->assertSame($tested, $printed);
    }

    // ---- the rules of the file ----------------------------------------------------------------------------------

    public function test_the_template_holds_no_digit(): void
    {
        $template = (string) file_get_contents(resource_path('views/filament/pages/new-project-instruction.blade.php'));
        $body = preg_replace(['/\{\{--.*?--\}\}/s', '/<\/?h[1-6]\b/'], '', $template);

        $this->assertSame(0, preg_match_all('/\d/', $body, $m), 'a digit typed in the template (tag names h1-h6 do not count): '.implode('', $m[0] ?? []));
    }

    public function test_the_stylesheet_has_no_colour_of_ours(): void
    {
        $css = (string) file_get_contents(resource_path('css/filament/new-project.css'));
        $css = preg_replace('!/\*.*?\*/!s', '', $css);

        $this->assertSame(0, preg_match('/#[0-9a-fA-F]{3,8}\b|\brgba?\(|\bhsla?\(|\b(?:color|background(?:-color)?)\s*:/', $css), 'a colour literal or a painting property');
    }

    public function test_the_page_reads_the_document_without_a_cache(): void
    {
        $source = (string) file_get_contents(app_path('Support/Project/NewProjectGuide.php')).(string) file_get_contents(app_path('Filament/Pages/NewProjectInstruction.php'));
        $code = preg_replace('!/\*.*?\*/!s', '', $source);

        $this->assertDoesNotMatchRegularExpression('/Cache::|cache\(|remember|static\s+\$|#\[Computed|#\[Lazy/', $code);
    }
}
