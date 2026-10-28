<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

/**
 * docs/tasks/P-403. The screen "Розробка" lists every test method (P-399) in markup that closed
 * <details> still carry, so the page grows with the tests. The owner kept it as it is; "fine for
 * now" without a guard is a sign, not a rule, so this is the guard.
 *
 * What is measured and what is not. BYTES are measured: the markup of the same corpus is the same
 * byte for byte in a quiet container and in a noisy one. TIME is only PRINTED, never a reason to
 * fail: in a shared container it also counts a neighbour's run (the same stance as tools/verify.sh,
 * which prints that it did not check the container for quiet instead of pretending it knows).
 *
 * The ceiling is 1 MiB, the owner's figure, and lives here on purpose: a setting nobody reads is
 * worse than none (P-388). Do not raise it to turn this green; being red is its job.
 *
 * 28.10, P-531: the page had crossed the ceiling - 1 050 924 bytes - and the owner chose the first way
 * out that the message named, so the method names left the markup and wait to be opened. The same request
 * now gives 720 938, about 69% of the ceiling. The swollen-corpus test swells in FILES for the same
 * reason: with lazy names, many methods in few files no longer reach the markup at all.
 *
 * Today's number (P-403, 2026-10-20): MEASURED_BYTES below, one request as a full-access user over
 * the real tests/ and docs/tasks. P-399 had measured 736 KB / 114 ms on 3 783 methods before more
 * cards merged; its rejected first variant gave 1.4 MB and does not fit under the ceiling.
 */
class DevelopmentPageWeightTest extends TestCase
{
    use RefreshDatabase;

    private const CEILING_BYTES = 1048576;

    /**
     * The page size on 2026-10-21 (P-408, with the block of the channels): 773 644 bytes, 756 KB, about 74% of
     * the ceiling - 762 209 on 2026-10-20, and 769 568 on this tree on 2026-10-21 before the block, so the
     * block itself is about 2.5 KB. A reader sees where the ceiling stands, not only the ceiling.
     *
     * Measured HERE, in the main tree, on purpose: the same page in an agent's worktree gives 773 608, 36 bytes
     * less, because git cannot be read from a worktree inside the container and the notice of P-373 falls back
     * to its "unknown" sentence, which is shorter than "N commits are not pushed".
     */
    private const MEASURED_BYTES = 720938;

    private ?string $fixture = null;

    protected function tearDown(): void
    {
        if ($this->fixture !== null) {
            foreach (glob($this->fixture.'/*/*/*') ?: [] as $f) {
                @unlink($f);
            }
            foreach (glob($this->fixture.'/*/*') ?: [] as $d) {
                @rmdir($d);
            }
            foreach (glob($this->fixture.'/*') ?: [] as $d) {
                @rmdir($d);
            }
            @rmdir($this->fixture);
        }

        parent::tearDown();
    }

    /** @return array{0: int, 1: float} bytes of the markup and milliseconds the request took */
    private function openThePage(): array
    {
        $user = User::factory()->fullAccess()->create();
        $start = hrtime(true);
        $html = $this->actingAs($user)->get('/admin/development')->assertOk()->getContent();
        $ms = (hrtime(true) - $start) / 1e6;

        return [strlen($html), $ms];
    }

    private function assertWithinCeiling(int $bytes, float $ms): void
    {
        // Printed, not asserted: this also measures whatever else runs in the container beside us.
        fwrite(STDERR, sprintf(
            "\n[P-403] Розробка: %d байт (%.0f КБ) при стелі %d; запит %.0f мс - час лише друкується, "
            .'бо в спільному контейнері він містить і чужу роботу, тому підставою для червоного не є.'."\n",
            $bytes, $bytes / 1024, self::CEILING_BYTES, $ms
        ));

        if ($bytes > self::CEILING_BYTES) {
            $this->fail(sprintf(
                'Розмітка сторінки «Розробка» %d байт (%.0f КБ) - понад стелю 1 МБ (%d). Назви методів уже ліниві '
                .'(P-531), тож завеликим став перелік ФАЙЛІВ. Вихід той самий механізм на крок вище: показувати '
                .'каталоги, а файли в них - коли каталог розкрито. Вибір за власником, не за цим тестом: стелю не '
                .'піднімати й не виносити в налаштування, щоб зеленіло (docs/tasks/P-403).',
                $bytes, $bytes / 1024, self::CEILING_BYTES
            ));
        }
    }

    public function test_the_development_page_markup_stays_under_one_mebibyte(): void
    {
        [$bytes, $ms] = $this->openThePage();

        $this->assertWithinCeiling($bytes, $ms);
        $this->assertGreaterThan(100000, $bytes, 'the page is suspiciously small: the list of tests is not on it');
        // the recorded number is a note, not a limit: it only has to be a number that fits, or the note lies
        $this->assertLessThan(self::CEILING_BYTES, self::MEASURED_BYTES);
    }

    public function test_a_swollen_corpus_turns_the_guard_red_and_the_message_names_both_ways_out(): void
    {
        // P-531: the names of the methods no longer reach the markup, so a corpus of a few files with many
        // methods proves nothing any more. What the markup still carries, once per FILE, is its path - three
        // times over (the attribute, the click and the name), which is why the swelling is in files now.
        $this->fixture = sys_get_temp_dir().'/dev-weight-'.bin2hex(random_bytes(6));
        for ($g = 0; $g < 60; $g++) {
            $dir = $this->fixture.'/Feature/GroupNumber'.$g.'WithARatherLongName';
            mkdir($dir, 0777, true);
            for ($f = 0; $f < 36; $f++) {
                $name = 'W'.$g.'N'.$f.'ARatherLongDescriptiveFileNameThatReadsLikeASentenceTest';
                // The phrase is torn in two on purpose, as the fixture above it always was: a whole
                // the phrase spelled whole - even inside a comment - would be counted as a test of OURS by the grep
                // of DevelopmentTestsSectionTest, and that count is a check, not a formality.
                $method = '    public '.'function test_one() {}
';
                file_put_contents($dir.'/'.$name.'.php', "<?php
class {$name} {
".$method.'}
');
            }
        }
        config(['development.tests_dir' => $this->fixture]);

        [$bytes, $ms] = $this->openThePage();
        $this->assertGreaterThan(self::CEILING_BYTES, $bytes, 'the fixture is too small to prove anything');

        try {
            $this->assertWithinCeiling($bytes, $ms);
            $this->fail('the guard stayed green over 1 MiB');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('ліниві', $e->getMessage());
            $this->assertStringContainsString('коли каталог розкрито', $e->getMessage());
            $this->assertStringContainsString('Вибір за власником', $e->getMessage());
        }
    }
}
