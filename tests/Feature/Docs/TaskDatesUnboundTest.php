<?php

namespace Tests\Feature\Docs;

use Tests\TestCase;

/**
 * docs/tasks/M-17-id-in-the-wrong-place.md: three commits named their card in the
 * subject, in brackets, instead of at the start of the first body line. M-06 reads
 * the body, so nothing bound them — and rule 19, which counts the commits that same
 * binding found, saw zero and said nothing. A card could sit `todo` over finished
 * work with the board green.
 *
 * These tests drive `tools/task-dates.sh` against a throw-away repository built in
 * `storage/app/testing`, because the discrimination lives in the script: the PHP side
 * never calls git, it only reads what the script wrote. The repository under test is
 * never this one.
 */
class TaskDatesUnboundTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = storage_path('app/testing/unbound-'.getmypid());
        $this->rm($this->repo);
        @mkdir($this->repo.'/docs/tasks', 0777, true);
        @mkdir($this->repo.'/tools', 0777, true);
        @mkdir($this->repo.'/.claude/agents', 0777, true);
        copy(base_path('tools/task-dates.sh'), $this->repo.'/tools/task-dates.sh');
        chmod($this->repo.'/tools/task-dates.sh', 0755);

        $this->card('A-01', 'First card');
        $this->card('A-02', 'Second card');

        $this->git('init -q -b main');
        $this->git('config user.email nobody@example.test');
        $this->git('config user.name Nobody');
        $this->git('config commit.gpgsign false');
        $this->commit('docs: the cards themselves', ['docs']);
    }

    protected function tearDown(): void
    {
        $this->rm($this->repo);

        parent::tearDown();
    }

    private function rm(string $path): void
    {
        if (is_dir($path)) {
            exec('rm -rf '.escapeshellarg($path));
        }
    }

    private function card(string $id, string $label): void
    {
        file_put_contents($this->repo."/docs/tasks/{$id}-a-card.md", "# {$id}: {$label}\n\n```\nID:           {$id}\nСтатус:       todo\n```\n");
    }

    /** @return array{0: int, 1: string} */
    private function sh(string $command): array
    {
        $out = [];
        $code = 0;
        exec('cd '.escapeshellarg($this->repo).' && '.$command.' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    private function git(string $args): string
    {
        [$code, $out] = $this->sh('git '.$args);
        $this->assertSame(0, $code, "git {$args}: {$out}");

        return $out;
    }

    /**
     * One commit with a chosen subject and body, touching the given areas:
     * `docs` the cards, `code` a PHP file, `claude` an agent definition, `rules` CLAUDE.md.
     *
     * @param  list<string>  $areas
     */
    private function commit(string $subject, array $areas, string $body = 'Some prose about the change.'): string
    {
        $stamp = md5($subject.implode(',', $areas).$body);
        foreach ($areas as $area) {
            match ($area) {
                'docs' => file_put_contents($this->repo.'/docs/tasks/A-01-a-card.md', "# A-01: First card\n\n```\nID:           A-01\nСтатус:       todo\n```\n{$stamp}\n"),
                'code' => file_put_contents($this->repo.'/thing.php', "<?php // {$stamp}\n"),
                'claude' => file_put_contents($this->repo.'/.claude/agents/porter.md', "porter {$stamp}\n"),
                'rules' => file_put_contents($this->repo.'/CLAUDE.md', "# rules\n{$stamp}\n"),
            };
        }
        $this->git('add -A');
        $message = $subject."\n\n".$body."\n";
        file_put_contents($this->repo.'/.git/MESSAGE', $message);
        $this->git('commit -q -F .git/MESSAGE');

        return trim($this->git('rev-parse --short HEAD'));
    }

    private function dates(): string
    {
        [$code, $out] = $this->sh('bash tools/task-dates.sh');
        $this->assertSame(0, $code, $out);

        return $out;
    }

    /** @return list<string> the `!unbound` lines, which are what this card is about */
    private function unbound(string $output): array
    {
        return array_values(array_filter(
            preg_split('/\n/', $output),
            fn (string $line) => str_starts_with($line, '!unbound') && $line !== '!unbound-scan',
        ));
    }

    public function test_an_id_in_the_subject_with_nothing_binding_the_commit_is_reported(): void
    {
        $hash = $this->commit('feat(x): the thing now works (A-02)', ['code']);

        $lines = $this->unbound($this->dates());

        $this->assertCount(1, $lines, 'exactly the commit that named a card and bound to none');
        $this->assertSame("!unbound\t{$hash}\tA-02\tfeat(x): the thing now works (A-02)", $lines[0]);
    }

    public function test_the_scan_marker_is_written_even_when_nothing_is_found(): void
    {
        $this->commit('feat(x): a commit that names no card', ['code']);

        $out = $this->dates();

        $this->assertStringContainsString("\n!unbound-scan\n", "\n".$out);
        $this->assertSame([], $this->unbound($out), 'nothing named, nothing reported');
    }

    public function test_a_commit_named_in_commits_tsv_is_not_reported(): void
    {
        $hash = $this->commit('feat(x): the thing now works (A-02)', ['code']);
        file_put_contents($this->repo.'/docs/tasks/COMMITS.tsv', "# the way out\n{$hash}\tA-02\n");
        $this->commit('docs: name the commit the convention missed', ['docs']);

        $out = $this->dates();

        $this->assertSame([], $this->unbound($out), 'COMMITS.tsv stays the way out');
        $this->assertStringContainsString("A-02\t", $out);
        $this->assertStringContainsString($hash, $out, 'and the commit counts as the card\'s code');
    }

    public function test_a_commit_whose_body_opens_with_the_id_is_bound_and_not_reported(): void
    {
        $hash = $this->commit('feat(x): the thing now works', ['code'], "A-02. The card asked for it.\n");

        $out = $this->dates();

        $this->assertSame([], $this->unbound($out));
        $this->assertStringContainsString($hash, $out, 'bound the way M-06 says');
    }

    public function test_a_commit_naming_no_card_stays_invisible_as_before(): void
    {
        $this->commit('fix(x): a subject about UTF-8 and ADR-0014, naming no card', ['code']);

        $this->assertSame([], $this->unbound($this->dates()), 'a commit with no card ID is invisible by design');
    }

    public function test_a_subject_naming_a_card_that_does_not_exist_is_not_reported(): void
    {
        $this->commit('feat(x): the thing now works (Z-99)', ['code']);

        $this->assertSame([], $this->unbound($this->dates()), 'only a real card can be named');
    }

    public function test_a_commit_touching_only_docs_is_not_reported_whatever_its_subject(): void
    {
        $this->commit('docs: card A-02, what it is for', ['docs']);

        $this->assertSame([], $this->unbound($this->dates()), 'the card itself is written by commits naming it');
    }

    public function test_a_commit_naming_a_card_only_in_body_prose_is_not_reported(): void
    {
        // The 49 commits of the current history are this shape: the body refers to a
        // neighbouring card in a sentence, which M-06 decided is a mention, not a claim.
        $this->commit(
            'fix(x): the block shows whole hryvnias',
            ['code'],
            "The owner's rule is that money never shows kopecks. A-02 made that visible\nrather than harmless.\n",
        );

        $this->assertSame([], $this->unbound($this->dates()), 'prose in the body is a reference, not a failed attribution');
    }

    public function test_a_commit_touching_only_the_rules_file_is_not_reported(): void
    {
        $this->commit('docs: write down what A-02 taught us', ['rules']);

        $this->assertSame([], $this->unbound($this->dates()), 'CLAUDE.md is process, not a card\'s code');
    }

    public function test_a_commit_touching_only_an_agent_definition_is_not_reported(): void
    {
        $this->commit('docs: card A-02 and the agent that will do it', ['docs', 'claude']);

        $this->assertSame([], $this->unbound($this->dates()), '.claude/ is configuration, not the card\'s code');
    }

    public function test_an_agent_definition_alone_does_not_make_a_commit_the_cards_code(): void
    {
        $hash = $this->commit('docs: the scout role', ['docs', 'claude'], "A-02. Writing the role down.\n");

        $out = $this->dates();

        $rows = implode("\n", array_filter(
            preg_split('/\n/', $out),
            fn (string $line) => $line !== '' && $line[0] !== '#' && ! str_starts_with($line, '!'),
        ));
        $this->assertStringNotContainsString($hash, $rows, '.claude/ is not code, so there is nothing to count');
        $this->assertMatchesRegularExpression("/^A-02\t\S+\t\t\d+\t0\s*\$/m", $rows);
    }
}
