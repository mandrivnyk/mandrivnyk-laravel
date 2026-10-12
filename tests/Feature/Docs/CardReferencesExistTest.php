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

    private const FORMAT_M = 'B-{$order.id}-X';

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

    /** A card with the given prefix, made from the fixture A-04, so that prefix becomes one of the board. */
    private function cardWithPrefix(string $prefix): void
    {
        $text = str_replace('A-04', $prefix.'-05', (string) file_get_contents($this->cards.'/A-04-fourth.md'));
        file_put_contents($this->cards.'/'.$prefix.'-05-extra.md', $text);
    }

    private function doc(string $name, string $text): void
    {
        file_put_contents($this->docs.'/'.$name, $text);
    }

    public function test_a_card_that_does_not_exist_is_named_with_file_and_line(): void
    {
        $this->doc('decisions/0099-x.md', "# ADR\n\nthe fixture card A-01 is real\nand this one is not: A-77.\n");

        $this->assertSame(['0099-x.md:4 names card [A-77], which does not exist'], $this->rule27(self::FORMAT_M));
    }

    public function test_an_existing_card_is_not_a_finding_in_any_file_of_the_tree(): void
    {
        $this->doc('decisions/0099-x.md', "A-01, A-02 and A-04.\n");
        $this->doc('MILESTONES.md', "see A-03\n");

        $this->assertSame([], $this->rule27(self::FORMAT_M));
    }

    public function test_b_19_is_a_reference_and_b_77_x_is_an_order_number(): void
    {
        $this->cardWithPrefix('B');
        $this->doc('decisions/0099-x.md', "the card B-19 was done;\nthe order B-77-X was paid.\n");

        // B-19 is a reference to a card that does not exist here: it is judged. B-77-X is not.
        $this->assertSame(['0099-x.md:1 names card [B-19], which does not exist'], $this->rule27(self::FORMAT_M));
    }

    public function test_the_same_text_with_another_format_reads_b_77_as_a_reference(): void
    {
        $this->cardWithPrefix('B');
        $this->doc('decisions/0099-x.md', "the order B-77-X was paid.\n");

        $this->assertSame(['0099-x.md:1 names card [B-77], which does not exist'], $this->rule27('#100{$order.id}'));
    }

    public function test_head_and_suffix_are_the_settings_not_the_rule(): void
    {
        $this->cardWithPrefix('B');
        $this->cardWithPrefix('Z');
        $this->doc('decisions/0099-x.md', "order Z-77-Q and order B-77-X\n");

        $this->assertSame(['0099-x.md:1 names card [B-77], which does not exist'], $this->rule27('Z-{$order.id}-Q'));
        $this->assertSame(['0099-x.md:1 names card [Z-77], which does not exist'], $this->rule27(self::FORMAT_M));
    }

    public function test_an_existing_card_prefix_can_be_the_head_of_the_number_too(): void
    {
        // the fixture prefix A- is a real card prefix (A-01 exists); A-2050-X is a number under this format
        $this->doc('decisions/0099-x.md', "A-01 and order A-77-X\n");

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
        // P-261: rule 27 narrows the shared form to prefixes of the board and numbers below 900,
        // rule 8 (a field that holds nothing else) keeps the whole form; here no token qualifies
        $this->assertSame([], $unknown('27', $found));
        $this->assertSame(['Q-77', 'B-123', 'Z-55'], $unknown('8', $found));
    }

    public function test_a_missing_card_in_backticks_is_a_finding_in_the_form_of_adr_0031(): void
    {
        $this->doc('decisions/0099-x.md', "- `A-77` (an entry for the checks) gets the normal path\n");

        $this->assertSame(['0099-x.md:1 names card [A-77], which does not exist'], $this->rule27(self::FORMAT_M));
    }

    public function test_a_prefix_that_is_not_on_the_board_is_not_a_reference_and_one_that_is_is(): void
    {
        $this->doc('decisions/0099-x.md', "invoice Q-77, hosting H-93700, B-12\n");
        $this->assertSame([], $this->rule27(self::FORMAT_M), 'no card has the prefix Q, H or B');

        $this->cardWithPrefix('B');
        $this->assertSame(['0099-x.md:1 names card [B-12], which does not exist'], $this->rule27(self::FORMAT_M));
    }

    public function test_the_prefixes_are_read_from_the_id_field_not_from_the_file_name(): void
    {
        // a file named like a card of prefix Z whose ID field says A: the prefix is A
        $text = str_replace('A-04', 'A-06', (string) file_get_contents($this->cards.'/A-04-fourth.md'));
        file_put_contents($this->cards.'/Z-06-x.md', $text);
        $this->doc('decisions/0099-x.md', "Z-12 and A-12\n");

        $this->assertSame(['0099-x.md:1 names card [A-12], which does not exist'], $this->rule27(self::FORMAT_M));
    }

    public function test_numbers_from_900_are_placeholders_and_below_900_are_judged(): void
    {
        $this->doc('decisions/0099-x.md', "A-901 A-999 A-1000\nA-899 A-77\n");

        $this->assertSame([
            '0099-x.md:2 names card [A-899], which does not exist',
            '0099-x.md:2 names card [A-77], which does not exist',
        ], $this->rule27(self::FORMAT_M));
    }

    public function test_the_command_lists_rule_27_with_a_title_and_fails_on_the_finding(): void
    {
        $this->doc('decisions/0099-x.md', "x\nA-77\n");

        $code = Artisan::call('docs:tasks:check', ['--path' => $this->cards, '--docs' => $this->docs]);
        $out = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/^\[27\] .+ \(блокувальне\): 1$/mu', $out);
        $this->assertStringContainsString('0099-x.md:2 — names card [A-77], which does not exist', $out);
    }

    public function test_without_a_docs_tree_the_rule_does_not_run(): void
    {
        $this->doc('decisions/0099-x.md', "A-77\n");

        $found = (new TaskChecker)->check(TaskCorpus::load($this->cards));

        $this->assertSame([], array_values(array_filter($found, fn ($x) => $x->rule === '27')));
    }
}
