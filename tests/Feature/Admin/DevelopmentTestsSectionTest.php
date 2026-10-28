<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Development;
use App\Models\User;
use App\Support\Docs\TestCorpus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-399. The section "Тести" of the screen "Розробка" lists the test files as they
 * lie on disk and starts nothing. These tests point it at a throwaway tree (config
 * `development.tests_dir`) so the expected numbers are known; the last two read the real tests/.
 *
 * Measured 2026-10-20, quiet container, tree after P-396 and P-397: 3 769 methods `test_` in 396
 * files by grep; `artisan test --list-tests` 4 138 and `artisan test` 4 138. The older "4 138
 * against 4 125" was two measurements on a tree that moved (13 tests were merged between them).
 */
class DevelopmentTestsSectionTest extends TestCase
{
    use RefreshDatabase;

    private string $tests;

    private string $cards;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tests = sys_get_temp_dir().'/dev-tests-'.bin2hex(random_bytes(6));
        $this->write('Unit/PlainTest.php', "<?php\nclass PlainTest {\n    public function test_one() {}\n    public function test_two() {}\n}\n");
        $this->write('Feature/Orders/CartTest.php', <<<'PHP'
        <?php
        use PHPUnit\Framework\Attributes\DataProvider;
        use PHPUnit\Framework\Attributes\Test;
        class CartTest {
            #[DataProvider('widths')]
            public function test_with_provider(int $w) {}
            #[Test]
            public function it_is_marked_by_attribute() {}
            public function testCamelCase() {}
            public function helper() {}
            // public function test_in_a_comment() {}
            public function test_with_a_string() { $x = 'public function test_in_a_string() {}'; }
        }
        PHP);
        $this->write('Feature/RootTest.php', "<?php\nclass RootTest {\n    public function test_root() {}\n}\n");
        $this->write('Browser/EyeTest.php', "<?php\nclass EyeTest {\n    public function test_eye() {}\n}\n");
        $this->write('Feature/NotATestHelper.php', "<?php\nclass NotATestHelper {\n    public function test_ignored() {}\n}\n");
        $this->write('Feature/.claude/worktrees/x/tests/Feature/CopyTest.php', "<?php\nclass CopyTest {\n    public function test_copy() {}\n}\n");
        $this->cards = sys_get_temp_dir().'/dev-tests-cards-'.bin2hex(random_bytes(6));
        mkdir($this->cards);
        foreach (glob(__DIR__.'/../../Fixtures/Docs/valid/*.md') as $file) {
            copy($file, $this->cards.'/'.basename($file));
        }
        config(['development.tests_dir' => $this->tests, 'development.tasks_dir' => $this->cards, 'development.dates_file' => $this->cards.'/DATES.tsv']);
    }

    protected function tearDown(): void
    {
        $this->remove($this->tests);
        $this->remove($this->cards);

        parent::tearDown();
    }

    private function write(string $path, string $body): void
    {
        $full = $this->tests.'/'.$path;
        @mkdir(dirname($full), 0777, true);
        file_put_contents($full, $body);
    }

    private function remove(string $path): void
    {
        if (is_file($path)) {
            unlink($path);

            return;
        }
        foreach (glob($path.'/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            if (in_array(basename($entry), ['.', '..'], true)) {
                continue;
            }
            $this->remove($entry);
        }
        rmdir($path);
    }

    private function section(): string
    {
        $html = $this->actingAs(User::factory()->fullAccess()->create())
            ->get('/admin/development')->assertOk()->getContent();
        $this->assertStringContainsString('data-tests', $html);

        return explode('</section>', explode('data-tests>', $html)[1])[0];
    }

    /** P-531: the screen with ONE file opened - its method names are in the markup only then. */
    private function opened(string $path): string
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        return Livewire::test(Development::class)->call('toggleTestFile', $path)->html();
    }

    public function test_the_reader_counts_methods_by_what_phpunit_would_take_for_a_test(): void
    {
        $corpus = TestCorpus::load($this->tests);

        $this->assertSame(2, $corpus->methodCount('Unit'));
        // test_with_provider, the #[Test] one, testCamelCase and test_with_a_string; not helper(), not the comment, not the string
        $this->assertSame(5, $corpus->methodCount('Feature'));
        $this->assertSame(1, $corpus->methodCount('Browser'));
        $this->assertSame(1, $corpus->providerCount());
        $this->assertSame(['Feature/Orders/CartTest.php', 'Feature/RootTest.php'], array_column($corpus->files['Feature'], 'path'));
    }

    public function test_a_method_written_inside_a_heredoc_is_not_a_method(): void
    {
        $source = "<?php\nclass HeredocTest {\n    public function test_real() {\n        \$s = <<<'X'\n    public function test_inside() {}\nX;\n    }\n}\n";

        $this->assertSame(['test_real'], array_column(TestCorpus::parse($source)['methods'], 'name'));
        $this->assertSame('HeredocTest', TestCorpus::parse($source)['class']);
    }

    public function test_a_directory_called_dot_claude_is_never_entered(): void
    {
        $paths = array_column(TestCorpus::load($this->tests)->allFiles(), 'path');

        $this->assertNotContains('Feature/.claude/worktrees/x/tests/Feature/CopyTest.php', $paths);
        foreach ($paths as $path) {
            $this->assertStringNotContainsString('CopyTest', $path);
        }
        $this->assertStringNotContainsString('test_copy', $this->section());
    }

    public function test_the_screen_lists_files_grouped_with_a_count_in_every_group_heading(): void
    {
        $html = $this->section();

        $this->assertMatchesRegularExpression('/data-test-suite="Unit".*?Unit <span[^>]*>2 методів у 1 файлах/s', $html);
        $this->assertMatchesRegularExpression('/data-test-suite="Feature".*?Feature <span[^>]*>5 методів у 2 файлах/s', $html);
        $this->assertMatchesRegularExpression('/data-test-group="Feature\/Orders".*?Orders <span[^>]*>4 методів у 1 файлах/s', $html);
        $this->assertStringContainsString('data-test-file="Feature/Orders/CartTest.php"', $html);

        // P-531: the names wait for the file to be opened - that is what keeps the markup under the ceiling.
        $this->assertStringNotContainsString('test_with_provider', $html);
        $opened = $this->opened('Feature/Orders/CartTest.php');
        $this->assertStringContainsString('test_with_provider', $opened);
        $this->assertStringContainsString('it_is_marked_by_attribute', $opened);
        $this->assertStringNotContainsString('test_in_a_comment', $opened);
        $this->assertStringNotContainsString('test_ignored', $opened);
    }

    public function test_every_group_is_a_details_element_and_none_is_open_by_default(): void
    {
        $html = $this->section();

        // suites, catalogues and files: 3 + 2 (Orders, and the root of Feature) + 1 (Unit root) + 1 (Browser root) + files
        $this->assertSame(substr_count($html, '<details'), substr_count($html, '</details>'));
        $this->assertGreaterThanOrEqual(10, substr_count($html, '<details'));
        $this->assertStringNotContainsString('<details open', $html);
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*\sopen[\s>=]/', $html);
        $this->assertStringContainsString('<summary', $html);
    }

    public function test_the_browser_tests_are_apart_marked_and_said_not_to_be_in_the_ordinary_run(): void
    {
        $html = $this->section();

        $this->assertStringContainsString('data-test-browser-mark', $html);
        $this->assertStringContainsString('data-test-browser-note', $html);
        $this->assertStringContainsString('не входять', $html);
        $this->assertStringContainsString('tools/browser.sh', $html);
        // the mark and the note belong to the Browser group and to no other
        $this->assertSame(1, substr_count($html, 'data-test-browser-mark'));
        $this->assertStringNotContainsString('data-test-browser-mark', explode('data-test-suite="Browser"', $html)[0]);
        $this->assertStringContainsString('EyeTest.php', explode('data-test-suite="Browser"', $html)[1]);
        $this->assertStringNotContainsString('EyeTest.php', explode('data-test-suite="Browser"', $html)[0]);
    }

    public function test_the_numbers_line_names_files_and_does_not_pose_as_the_number_of_a_run(): void
    {
        $html = $this->section();

        $this->assertStringContainsString('У файлах написано <strong>8</strong> методів-тестів у 4 файлах', $html);
        $this->assertStringContainsString('у звичайному прогоні (<code>artisan test</code>: Unit і Feature) — 7, браузерних — 1', $html);
        $this->assertStringContainsString('провайдером даних', $html);
        $this->assertStringContainsString('з файлів не видно', $html);
        $this->assertDoesNotMatchRegularExpression('/тестів:\s*\d/u', $html);
    }

    public function test_a_file_added_to_the_tree_appears_on_the_next_open_without_any_command(): void
    {
        $this->assertStringNotContainsString('FreshTest.php', $this->section());

        $this->write('Feature/Orders/FreshTest.php', "<?php\nclass FreshTest {\n    public function test_fresh_a() {}\n    public function test_fresh_b() {}\n}\n");

        $html = $this->section();
        $this->assertStringContainsString('data-test-file="Feature/Orders/FreshTest.php"', $html);
        $this->assertStringContainsString('test_fresh_b', $this->opened('Feature/Orders/FreshTest.php'));
        $this->assertStringContainsString('У файлах написано <strong>10</strong> методів-тестів у 5 файлах', $html);
    }

    public function test_a_missing_tests_directory_is_said_and_is_not_an_empty_list(): void
    {
        config(['development.tests_dir' => $this->tests.'/nowhere']);

        $html = $this->section();
        $this->assertStringContainsString('не знайдено', $html);
        $this->assertStringNotContainsString('data-test-suite', $html);
    }

    public function test_the_reader_starts_no_process_and_keeps_nothing(): void
    {
        $source = (string) file_get_contents((new \ReflectionClass(TestCorpus::class))->getFileName());
        // the docblock is allowed to say "phpunit"; the code is not allowed to call anything that starts one
        $code = preg_replace('~/\*.*?\*/~s', '', $source);
        foreach (['exec(', 'shell_exec', 'proc_open', 'passthru', 'system(', 'popen', 'Process::', 'Artisan::', 'Cache::', 'cache('] as $call) {
            $this->assertStringNotContainsString($call, $code, "TestCorpus must not use {$call}");
        }
    }

    public function test_the_real_tests_directory_is_listed_with_its_three_suites_and_the_browser_one_apart(): void
    {
        $corpus = TestCorpus::load(base_path('tests'));

        $this->assertFalse($corpus->missing);
        $this->assertGreaterThan(0, $corpus->fileCount('Unit'));
        $this->assertGreaterThan(0, $corpus->fileCount('Feature'));
        $this->assertGreaterThan(0, $corpus->methodCount('Browser'));
        $this->assertGreaterThan($corpus->methodCount('Browser'), $corpus->methodCount());
        foreach ($corpus->allFiles() as $file) {
            $this->assertStringNotContainsString('.claude', $file['path']);
            $this->assertNotSame([], $file['methods'], "{$file['path']} lists no test method: the reader misses them or the file has none");
        }
        // phpunit.xml names Unit and Feature and not Browser; the section says the same, so the xml must still say it
        $xml = (string) file_get_contents(base_path('phpunit.xml'));
        $this->assertStringContainsString('tests/Unit', $xml);
        $this->assertStringContainsString('tests/Feature', $xml);
        $this->assertStringNotContainsString('tests/Browser', $xml);
    }

    public function test_every_test_file_on_disk_is_on_the_screen_with_the_methods_grep_finds(): void
    {
        // `grep -c 'public function test_'` per file is the same count by another road. The reader may find more
        // (testCamel, #[Test]) but never fewer; only this file is left out, because its fixtures spell the phrase in strings.
        $corpus = TestCorpus::load(base_path('tests'));
        $byPath = array_column($corpus->allFiles(), null, 'path');
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('tests'), \FilesystemIterator::SKIP_DOTS));
        $files = 0;
        foreach ($walk as $f) {
            if (! $f->isFile() || ! str_ends_with($f->getFilename(), 'Test.php')) {
                continue;
            }
            $files++;
            $relative = substr($f->getPathname(), strlen(base_path('tests')) + 1);
            $this->assertArrayHasKey($relative, $byPath, "{$relative} is on disk and not on the screen");
            if ($f->getFilename() === 'DevelopmentTestsSectionTest.php') {
                continue;
            }
            $grep = preg_match_all('/public function test_/', (string) file_get_contents($f->getPathname()));
            $this->assertGreaterThanOrEqual($grep, count($byPath[$relative]['methods']), $relative);
        }
        $this->assertSame($files, $corpus->fileCount());
    }
}
