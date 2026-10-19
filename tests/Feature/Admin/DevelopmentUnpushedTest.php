<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Docs\UnpushedCommits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * docs/tasks/P-373: the screen "Розробка" says how many commits of main exist in one place.
 * Three states: fresh (0), behind (N), unknown. The third must never read as the first.
 * Real throwaway repositories under the system temp dir; nothing touches the project's git.
 */
class DevelopmentUnpushedTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $work;

    protected function setUp(): void
    {
        parent::setUp();

        $probe = new Process(['git', '--version']);
        try {
            $probe->run();
        } catch (\Throwable) {
        }
        if (! $probe->isSuccessful()) {
            $this->markTestSkipped('No git in this environment.');
        }

        $this->base = sys_get_temp_dir().'/unpushed-'.bin2hex(random_bytes(6));
        $this->work = $this->base.'/work';
        mkdir($this->base.'/remote.git', 0777, true);
        mkdir($this->work);
        $this->git($this->base.'/remote.git', 'init', '--bare', '-q', '-b', 'main');
        $this->git($this->work, 'init', '-q', '-b', 'main');
        $this->git($this->work, 'remote', 'add', 'origin', $this->base.'/remote.git');
        $this->commit('one');
        $this->git($this->work, 'push', '-q', 'origin', 'main');
    }

    protected function tearDown(): void
    {
        if (isset($this->base) && is_dir($this->base)) {
            (new Process(['rm', '-rf', $this->base]))->run();
        }

        parent::tearDown();
    }

    private function git(string $dir, string ...$args): void
    {
        $p = new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@t', ...$args], $dir);
        $p->mustRun();
    }

    private function commit(string $name): void
    {
        file_put_contents($this->work.'/'.$name, $name);
        $this->git($this->work, 'add', $name);
        $this->git($this->work, 'commit', '-q', '-m', $name);
    }

    private function screen(): string
    {
        config(['development.git_root' => $this->work]);

        return $this->actingAs(User::factory()->fullAccess()->create())->get('/admin/development')->assertOk()->getContent();
    }

    public function test_a_pushed_main_reads_zero_and_is_said_in_words(): void
    {
        $m = UnpushedCommits::measure($this->work);
        $this->assertSame(UnpushedCommits::FRESH, $m->state);
        $this->assertSame(0, $m->count);

        $html = $this->screen();
        $this->assertStringContainsString('data-unpushed="fresh"', $html);
        $this->assertStringContainsString('невідправлених комітів 0', $html);
    }

    public function test_unpushed_commits_are_counted_and_shown_as_a_state_needing_action(): void
    {
        $this->commit('two');
        $this->commit('three');

        $m = UnpushedCommits::measure($this->work);
        $this->assertSame(UnpushedCommits::BEHIND, $m->state);
        $this->assertSame(2, $m->count);

        $html = $this->screen();
        $this->assertStringContainsString('data-unpushed="behind"', $html);
        $this->assertStringContainsString('Невідправлених комітів: 2', $html);
        $this->assertStringContainsString('Потрібна дія', $html);
        $this->assertStringContainsString('dev-notice-warn" data-unpushed="behind"', $html);
    }

    public function test_an_unknown_remote_ref_is_not_zero(): void
    {
        $this->git($this->work, 'remote', 'remove', 'origin');
        $this->git($this->work, 'update-ref', '-d', 'refs/remotes/origin/main');

        $m = UnpushedCommits::measure($this->work);
        $this->assertSame(UnpushedCommits::UNKNOWN, $m->state);
        $this->assertNull($m->count);

        $html = $this->screen();
        $this->assertStringContainsString('data-unpushed="unknown"', $html);
        $this->assertStringNotContainsString('data-unpushed="fresh"', $html);
        $this->assertStringNotContainsString('невідправлених комітів 0', $html);
        $this->assertStringContainsString('Це не нуль', $html);
    }

    public function test_no_repository_and_no_git_are_unknown_too(): void
    {
        $empty = $this->base.'/not-a-repo';
        mkdir($empty);
        $this->assertSame(UnpushedCommits::UNKNOWN, UnpushedCommits::measure($empty)->state);

        $this->assertSame(UnpushedCommits::UNKNOWN, UnpushedCommits::measure($this->work, 'git-that-does-not-exist-373')->state);
    }
}
