<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * docs/tasks/P-88-repo-links.md: hashes and file paths on the card page lead into the
 * repository when `development.repo_url` is set, and stay plain text when it is not. The
 * fixture set is copied under base_path() so that paths come out relative, as they do for
 * the real docs/tasks; nothing here writes to docs/tasks.
 */
class DevelopmentRepoLinksTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURES = __DIR__.'/../../Fixtures/Docs/valid';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = base_path('storage/framework/testing/dev-links-'.bin2hex(random_bytes(6)));
        mkdir($this->root.'/tasks', 0777, true);
        mkdir($this->root.'/decisions');
        foreach (glob(self::FIXTURES.'/*.md') as $file) {
            copy($file, $this->root.'/tasks/'.basename($file));
        }
        file_put_contents($this->root.'/decisions/0030-screen.md', "# ADR 0030: Screen\n");
        $context = $this->root.'/tasks/A-02-second.md';
        file_put_contents($context, str_replace('Контекст:     docs/x.md;', 'Контекст:     ADR 0030;', file_get_contents($context)));
        file_put_contents($this->root.'/tasks/DATES.tsv', "# built 2026-10-03T16:42:07+02:00 HEAD 90737ba\nA-02\t2026-09-01\t\t2\t1\tdef5678\tdef5678|\n");
        config([
            'development.tasks_dir' => $this->root.'/tasks',
            'development.dates_file' => $this->root.'/tasks/DATES.tsv',
            'development.repo_url' => null,
            'development.repo_branch' => 'main',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->root.'/tasks/*'), glob($this->root.'/decisions/*')) as $file) {
            unlink($file);
        }
        rmdir($this->root.'/tasks');
        rmdir($this->root.'/decisions');
        rmdir($this->root);

        parent::tearDown();
    }

    private function card(): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())->get('/admin/development?card=A-02')->assertOk()->getContent();
    }

    private function rel(string $name): string
    {
        return substr($this->root, strlen(base_path()) + 1).'/'.$name;
    }

    public function test_the_commit_hash_is_a_link_to_the_commit(): void
    {
        config(['development.repo_url' => 'https://github.com/acme/repo']);

        $this->assertStringContainsString('href="https://github.com/acme/repo/commit/def5678"', $this->card());
    }

    public function test_the_card_path_and_the_decision_path_are_links_to_the_same_files(): void
    {
        config(['development.repo_url' => 'https://github.com/acme/repo']);
        $html = $this->card();

        $this->assertStringContainsString('href="https://github.com/acme/repo/blob/main/'.$this->rel('tasks/A-02-second.md').'"', $html);
        $this->assertStringContainsString('href="https://github.com/acme/repo/blob/main/'.$this->rel('decisions/0030-screen.md').'"', $html);
    }

    public function test_the_address_comes_from_the_setting_not_from_the_code(): void
    {
        config(['development.repo_url' => 'https://github.com/acme/repo/', 'development.repo_branch' => 'trunk']);
        $html = $this->card();
        $this->assertStringContainsString('href="https://github.com/acme/repo/commit/def5678"', $html);
        $this->assertStringContainsString('/acme/repo/blob/trunk/', $html);

        config(['development.repo_url' => 'https://git.example.org/other/place']);
        $html = $this->card();
        $this->assertStringContainsString('href="https://git.example.org/other/place/commit/def5678"', $html);
        $this->assertStringNotContainsString('github.com/acme', $html);
    }

    public function test_without_an_address_hashes_and_paths_stay_text_and_no_link_appears(): void
    {
        foreach ([null, '', '   ', 'git@github.com:acme/repo.git', 'javascript:alert(1)'] as $value) {
            config(['development.repo_url' => $value]);
            $html = $this->card();

            $this->assertStringContainsString('<code>def5678</code>', $html);
            $this->assertStringContainsString('<code>'.$this->rel('tasks/A-02-second.md').'</code>', $html);
            $this->assertStringNotContainsString('/commit/', $html);
            $this->assertStringNotContainsString('/blob/', $html);
            $this->assertStringNotContainsString('github.com', $html);
            $this->assertStringNotContainsString('rel="noopener"', $html, 'no repository link may be rendered: '.var_export($value, true));
        }
    }

    public function test_a_path_outside_the_repository_is_not_linked(): void
    {
        config(['development.repo_url' => 'https://github.com/acme/repo']);

        $this->assertNull(\App\Support\Docs\RepoLinks::file('/tmp/elsewhere/A-01.md'));
        $this->assertNull(\App\Support\Docs\RepoLinks::file('docs/../.env'));
        $this->assertNull(\App\Support\Docs\RepoLinks::commit('not a hash"><script>'));
    }

    public function test_the_screen_makes_no_network_request_to_build_links(): void
    {
        Http::fake();
        config(['development.repo_url' => 'https://github.com/acme/repo']);

        $this->card();

        Http::assertNothingSent();
    }

    public function test_the_links_code_has_no_way_to_reach_the_network(): void
    {
        $code = file_get_contents(app_path('Support/Docs/RepoLinks.php'));
        $code = preg_replace('#/\*.*?\*/#s', '', $code);

        foreach (['Http::', 'curl_', 'file_get_contents', 'fopen', 'fsockopen', 'Guzzle', 'shell_exec', 'exec('] as $needle) {
            $this->assertStringNotContainsString($needle, $code);
        }
    }
}
