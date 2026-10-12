<?php

namespace Tests\Feature\Docs;

use App\Support\Docs\TaskCard;
use App\Support\Docs\TaskChecker;
use App\Support\Docs\TaskCorpus;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * P-256, rule 27: every card ID named in docs/**.md exists. The order number
 * has the same shape as a card ID (`M-2050-X`, with `M-` also a real card prefix),
 * so the two sides of that line are proved separately, and the head and suffix of
 * the number come from the format handed in (the shop setting), not from the rule.
 */
class CardReferencesExistTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/Docs';

    private const FORMAT_M = 'M-{$order.id}-X';

    private string $cards;

    private string $docs;

    protected function setUp(): void
    {
        parent::setUp();

        $root = sys_get_temp_dir().'/p256-'.bin2hex(random_bytes(6));
        $this->cards = $root.'/tasks';
        $this->docs = $root.'/docs';
        mkdir($this->cards, 0777, true);
        mkdir($this->docs.'/decisions', 0777, true);
        foreach (glob(self::FIXTURES.'/valid/*.md') as $file) {
            copy($file, $this->cards.'/'.basename($file));
        }
    }

    protected function tearDown(): void
    {
        $root = dirname($this->cards);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($root);

        parent::tearDown();
    }

    /** @return list<string> "file:line message" of rule 27 */
    private function rule27(?string $format): array
    {
        $found = (new TaskChecker($this->docs, $format))->check(TaskCorpus::load($this->cards));

        return array_values(array_map(
            fn ($x) => basename($x->path).':'.$x->line.' '.$x->message,
            array_filter($found, fn ($x) => $x->rule === '27'),
        ));
    }

    private function doc(string $name, string $text): void
    {
        file_put_contents($this->docs.'/'.$name, $text);
    }

    public function test_a_card_that_does_not_exist_is_named_with_file_and_line(): void
    {
        $this->doc('decisions/0099-x.md', "# ADR\n\nthe fixture card A-01 is real\nand this one is not: P-999.\n");

        $this->assertSame(['0099-x.md:4 names card [P-999], which does not exist'], $this->rule27(self::FORMAT_M));
    }

    public function test_an_existing_card_is_not_a_finding_in_any_file_of_the_tree(): void
    {
        $this->doc('decisions/0099-x.md', "A-01, A-02 and A-04.\n");
        $this->doc('MILESTONES.md', "see A-03\n");

        $this->assertSame([], $this->rule27(self::FORMAT_M));
    }

    public function test_m_19_is_a_reference_and_m_2050_x_is_an_order_number(): void
    {
        $this->doc('decisions/0099-x.md', "the card M-19 was done;\nthe order M-2050-X was paid.\n");

        // M-19 is a reference to a card that does not exist here: it is judged. M-2050-X is not.
        $this->assertSame(['0099-x.md:1 names card [M-19], which does not exist'], $this->rule27(self::FORMAT_M));
    }

    public function test_the_same_text_with_another_format_reads_m_2050_as_a_reference(): void
    {
        $this->doc('decisions/0099-x.md', "the order M-2050-X was paid.\n");

        $this->assertSame(['0099-x.md:1 names card [M-2050], which does not exist'], $this->rule27('#100{$order.id}'));
    }

    public function test_head_and_suffix_are_the_settings_not_the_rule(): void
    {
        $this->doc('decisions/0099-x.md', "order Z-2050-Q and order M-2050-X\n");

        $this->assertSame(['0099-x.md:1 names card [M-2050], which does not exist'], $this->rule27('Z-{$order.id}-Q'));
        $this->assertSame(['0099-x.md:1 names card [Z-2050], which does not exist'], $this->rule27(self::FORMAT_M));
    }

    public function test_an_existing_card_prefix_can_be_the_head_of_the_number_too(): void
    {
        // the fixture prefix A- is a real card prefix (A-01 exists); A-2050-X is a number under this format
        $this->doc('decisions/0099-x.md', "A-01 and order A-2050-X\n");

        $this->assertSame([], $this->rule27('A-{$order.id}-X'));
    }

    public function test_the_form_is_the_one_rule_8_reads(): void
    {
        $tokens = "A-01 Q-77 XA-02 A-1 B-123 (A-02) \\Z-55 v-12";
        preg_match_all(TaskCard::ID_REFERENCE, $tokens, $m);
        $this->assertSame(['A-01', 'Q-77', 'B-123', 'A-02', 'Z-55'], $m[0]);

        // rule 8 on the field and rule 27 on a doc report the same unknown tokens
        file_put_contents($this->cards.'/A-04-fourth.md', str_replace('Залежності:', 'Залежності:   A-01 Q-77 XA-02 A-1 B-123 (A-02) \\Z-55', file_get_contents($this->cards.'/A-04-fourth.md')));
        $this->doc('decisions/0099-x.md', $tokens."\n");
        $corpus = TaskCorpus::load($this->cards);
        $checker = new TaskChecker($this->docs, self::FORMAT_M);
        $unknown = fn (string $rule, array $fs) => array_values(array_unique(array_map(
            fn ($x) => preg_match('/\[([A-Z]-\d+)\]/', $x->message, $mm) ? $mm[1] : '',
            array_filter($fs, fn ($x) => $x->rule === $rule),
        )));
        $found = $checker->check($corpus);
        $this->assertSame(['Q-77', 'B-123', 'Z-55'], $unknown('27', $found));
        $this->assertSame(array_intersect(['Q-77', 'B-123', 'Z-55'], $unknown('8', $found)), $unknown('27', $found));
    }

    public function test_the_command_lists_rule_27_with_a_title_and_fails_on_the_finding(): void
    {
        $this->doc('decisions/0099-x.md', "x\nP-999\n");

        $code = Artisan::call('docs:tasks:check', ['--path' => $this->cards, '--docs' => $this->docs]);
        $out = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/^\[27\] .+ \(блокувальне\): 1$/mu', $out);
        $this->assertStringContainsString('0099-x.md:2 — names card [P-999], which does not exist', $out);
    }

    public function test_without_a_docs_tree_the_rule_does_not_run(): void
    {
        $this->doc('decisions/0099-x.md', "P-999\n");

        $found = (new TaskChecker)->check(TaskCorpus::load($this->cards));

        $this->assertSame([], array_values(array_filter($found, fn ($x) => $x->rule === '27')));
    }
}
