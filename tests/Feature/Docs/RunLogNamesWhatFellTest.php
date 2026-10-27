<?php

namespace Tests\Feature\Docs;

use App\Support\Docs\DailyReport;
use App\Support\Testing\FallenTests;
use App\Support\Testing\FlakyRuns;
use Tests\TestCase;

/**
 * P-511: the eleventh field of the run journal.
 *
 * The output in these fixtures is not invented: it was taken from a real red parallel run
 * (two throwaway tests in the container's /tmp, 27.10). A parallel run prints plain
 * ParaTest/PHPUnit output, so failures arrive in numbered sections - and risky tests,
 * warnings and runner deprecations are numbered exactly the same way, which is the one trap
 * this parsing has to walk past.
 */
class RunLogNamesWhatFellTest extends TestCase
{
    private function redOutput(): string
    {
        return <<<'OUT'
ParaTest v7.20.0 upon PHPUnit 12.5.35 by Sebastian Bergmann and contributors.

Processes:     2
Runtime:       PHP 8.4.25

EF.                                                                 3 / 3 (100%)

Time: 00:00.520, Memory: 48.50 MB

There was 1 error:

1) Tests\Feature\Sites\CartTest::test_the_second_one_errors
RuntimeException: beta blew up

/var/www/html/tests/Feature/Sites/CartTest.php:5

--

There was 1 failure:

1) Tests\Unit\MoneyTest::test_the_first_one_falls
alpha
Failed asserting that 2 is identical to 1.

/var/www/html/tests/Unit/MoneyTest.php:5

ERRORS!
Tests: 3, Assertions: 2, Errors: 1, Failures: 1.
OUT;
    }

    public function test_a_red_run_leaves_the_names(): void
    {
        $this->assertSame([
            'Tests\Feature\Sites\CartTest::test_the_second_one_errors',
            'Tests\Unit\MoneyTest::test_the_first_one_falls',
        ], FallenTests::names($this->redOutput()), 'both an error and a failure are tests that fell');

        $field = FallenTests::logField($this->redOutput());
        $this->assertStringContainsString('CartTest::test_the_second_one_errors', $field);
        $this->assertStringContainsString('MoneyTest::test_the_first_one_falls', $field);
        $this->assertStringNotContainsString("\t", $field, 'a tab in the field would shift every later field');
    }

    public function test_a_green_run_leaves_the_field_empty_and_not_absent(): void
    {
        $green = "Tests:  4735\n\nOK (4735 tests, 44646 assertions)\n";

        $this->assertSame([], FallenTests::names($green));
        $this->assertSame('', FallenTests::logField($green), 'empty means green; missing means we did not record names');
    }

    public function test_risky_tests_and_deprecations_are_not_failures(): void
    {
        $noisy = <<<'OUT'
There was 1 risky test:

1) Tests\Feature\Admin\ScreenTest::test_this_one_asserted_nothing
This test did not perform any assertions

--

There were 2 PHPUnit test runner deprecations:

1) Your XML configuration validates against a deprecated schema
2) Metadata found in doc-comment for method Foo::bar()

OK, but there were issues!
Tests: 4735, Assertions: 44646, Risky: 1.
OUT;

        $this->assertSame([], FallenTests::names($noisy), 'a risky test is not a test that fell');
        $this->assertSame('', FallenTests::logField($noisy));
    }

    public function test_more_than_ten_fallen_are_shortened(): void
    {
        $lines = ["There were 13 failures:\n"];
        for ($i = 1; $i <= 13; $i++) {
            $lines[] = $i.') Tests\Feature\Rental\BigTest::test_number_'.$i."\nFailed asserting something\n";
        }
        $field = FallenTests::logField(implode("\n", $lines)."\nFAILURES!\n");

        $this->assertStringContainsString('test_number_1,', $field);
        $this->assertStringContainsString('test_number_10,', $field);
        $this->assertStringNotContainsString('test_number_11', $field);
        $this->assertStringEndsWith('…ще 3', $field);
        $this->assertCount(FallenTests::LIMIT, FallenTests::fromLogField($field), 'the counter is not a test name');
    }

    public function test_the_eleventh_field_shifted_nothing_in_the_daily_report(): void
    {
        $root = sys_get_temp_dir().'/runlog-'.bin2hex(random_bytes(6));
        mkdir($root);

        // The same three runs twice: once as the journal wrote them before this card, once with
        // the eleventh field appended. Every number docs:day prints has to come out identical.
        $ten = [
            "2026-10-26T13:32:01\tmandrivnyk_app_test_q1\tmariadb-test\t24\t4700\t44000\t1\t88\t1\tfailed",
            "2026-10-26T13:33:40\tmandrivnyk_app_test_q2\tmariadb-test\t24\t4700\t44001\t0\t84\t0\tok",
            "2026-10-26T13:34:55\tmandrivnyk_app_test_q3\tmariadb-test\t24\t4700\t44001\t0\t90\t0\tok",
        ];
        $eleven = [
            $ten[0]."\tTests\\Unit\\MoneyTest::test_the_first_one_falls",
            $ten[1]."\t",
            $ten[2]."\t",
        ];
        file_put_contents($tenPath = $root.'/ten.tsv', implode("\n", $ten)."\n");
        file_put_contents($elevenPath = $root.'/eleven.tsv', implode("\n", $eleven)."\n");

        $before = DailyReport::runs('2026-10-26', $root, $tenPath);
        $after = DailyReport::runs('2026-10-26', $root, $elevenPath);
        $this->assertSame($before, $after, 'docs:day reads the first ten fields by number; nothing moved');
        $this->assertSame(3, $after['count']);
        $this->assertSame(1, $after['failed']);
        $this->assertSame(88, $after['median']);

        // And the three states the journal now has are three different sentences.
        $flaky = FlakyRuns::of($elevenPath, 4000);
        $this->assertSame(3, $flaky['full']);
        $this->assertSame(1, $flaky['red']);
        $this->assertSame(1, $flaky['named']);
        $this->assertSame(0, $flaky['unnamed']);
        $this->assertSame(['Tests\Unit\MoneyTest::test_the_first_one_falls' => ['count' => 1, 'days' => ['2026-10-26']]], $flaky['tests']);

        $old = FlakyRuns::of($tenPath, 4000);
        $this->assertSame(1, $old['unnamed'], 'a ten-field red row has no names, and empty would claim it was green');
        $this->assertSame(0, $old['named']);
        $this->assertSame([], $old['tests']);

        foreach (glob($root.'/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($root);
    }

    public function test_the_wrapper_appends_the_field_instead_of_inserting_it(): void
    {
        $script = (string) file_get_contents(base_path('tools/test-parallel.sh'));

        $this->assertSame(1, preg_match("~printf '([^']+)'~", $script, $m), 'one printf writes the line');
        $this->assertSame(11, substr_count($m[1], '%s'), 'the journal line has eleven fields');
        $this->assertSame(10, substr_count($m[1], '\\t'), 'ten separators between them');
        $this->assertStringContainsString('"$5" "$6" "${7:-}"', $script, 'the names are the LAST argument');
        $this->assertStringContainsString('tools/fallen-tests.php', $script, 'and they come from the measured parser');
    }
}
