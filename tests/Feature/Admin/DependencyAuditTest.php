<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Deps\DependencyAudit;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-374: the step that counts declared holes in borrowed code. It never touches
 * the network here: the answer of `composer audit` is fed in as JSON, so what is proved is
 * that the step LOOKS at the answer. Three states; zero is the only "fine".
 */
class DependencyAuditTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/depaudit-'.bin2hex(random_bytes(6));
        mkdir($this->root);
        file_put_contents($this->root.'/composer.lock', '{}');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->root);
        parent::tearDown();
    }

    private function advisories(): string
    {
        return "banner line\n".json_encode(['advisories' => ['league/commonmark' => [
            ['advisoryId' => 'PKSA-medium', 'title' => 'bypass', 'severity' => 'medium'],
            ['advisoryId' => 'PKSA-high', 'title' => 'quadratic', 'severity' => 'high'],
        ]], 'abandoned' => []], JSON_PRETTY_PRINT);
    }

    private function run_(string $composerOut, array $waivers = [], string $today = '2026-10-19', int $exit = 1): array
    {
        return DependencyAudit::run($this->root, $waivers, new DateTimeImmutable($today), fn () => [$exit, $composerOut]);
    }

    public function test_zero_holes_is_the_only_clean_state(): void
    {
        file_put_contents($this->root.'/composer.lock', json_encode(['packages' => [['name' => 'league/commonmark', 'version' => '2.10.4']]]));
        $r = $this->run_('{"advisories": [], "abandoned": [], "filter": []}', exit: 0);
        $this->assertSame('2.10.4', $r['commonmark'], 'the answer names what was audited');
        $this->assertStringContainsString('league/commonmark 2.10.4', DependencyAudit::verdict($r)[1]);
        $this->assertSame('clean', $r['composer']['state']);
        $this->assertSame(0, $r['composer']['count']);
        $this->assertFalse(DependencyAudit::failing($r));
    }

    public function test_declared_holes_are_counted_with_the_highest_weight_and_fail_the_step(): void
    {
        $r = $this->run_($this->advisories());
        $this->assertSame('holes', $r['composer']['state']);
        $this->assertSame(2, $r['composer']['count']);
        $this->assertSame('high', $r['composer']['max']);
        $this->assertStringContainsString('Заявлених дір: 2, найвища вага: high', $r['composer']['message']);
        $this->assertTrue(DependencyAudit::failing($r));
    }

    public function test_an_unreadable_answer_is_unknown_and_fails_not_zero(): void
    {
        $r = $this->run_('Could not resolve host', exit: 100);
        $this->assertSame('unknown', $r['composer']['state']);
        $this->assertNull($r['composer']['count']);
        $this->assertTrue(DependencyAudit::failing($r));
    }

    public function test_a_waiver_with_a_date_tolerates_visibly_and_expires(): void
    {
        $w = [['advisory' => 'PKSA-high', 'until' => '2026-10-31', 'reason' => 'fix not released']];
        $w[] = ['advisory' => 'PKSA-medium', 'until' => '2026-10-31', 'reason' => 'fix not released'];

        $live = $this->run_($this->advisories(), $w, '2026-10-31');
        $this->assertSame(2, $live['composer']['count'], 'tolerated holes stay in the count');
        $this->assertSame(2, $live['composer']['tolerated']);
        $this->assertStringContainsString('ТЕРПИМО до 2026-10-31', implode("\n", $live['composer']['lines']));
        $this->assertFalse(DependencyAudit::failing($live));
        $this->assertNotSame('ok', DependencyAudit::verdict($live)[0], 'a tolerated hole is not "fine"');

        $expired = $this->run_($this->advisories(), $w, '2026-11-01');
        $this->assertTrue(DependencyAudit::failing($expired));
        $this->assertStringContainsString('термін терпіння вийшов', implode("\n", $expired['composer']['lines']));
    }

    public function test_a_waiver_without_a_date_or_reason_is_ignored_and_said_so(): void
    {
        $r = $this->run_($this->advisories(), [['advisory' => 'PKSA-high'], ['advisory' => 'PKSA-medium', 'until' => '2099-01-01']]);
        $this->assertTrue(DependencyAudit::failing($r));
        $this->assertSame(0, $r['composer']['tolerated']);
        $this->assertStringContainsString('без дати чи причини терпіння не існує', implode("\n", $r['composer']['lines']));
    }

    public function test_no_js_dependencies_reads_as_zero_and_says_so(): void
    {
        $r = $this->run_('{"advisories": []}', exit: 0);
        $this->assertSame('clean', $r['js']['state'], 'no package.json: nothing declared, nothing to check');
        $this->assertSame(0, $r['js']['count']);
        $this->assertStringContainsString('Залежностей JS немає', $r['js']['message']);
        $this->assertStringNotContainsString('НЕ ПЕРЕВІРЕНО', $r['js']['message']);
        $this->assertFalse(DependencyAudit::failing($r));
        [$verdict, $sentence] = DependencyAudit::verdict($r);
        $this->assertSame('ok', $verdict, 'clean PHP and no JS dependencies is "ok", not "partial"');
        $this->assertStringContainsString('JS: залежностей немає.', $sentence);

        file_put_contents($this->root.'/package.json', '{"private": true, "devDependencies": {}}');
        $this->assertSame('ok', DependencyAudit::verdict($this->run_('{"advisories": []}', exit: 0))[0], 'a package.json that declares nothing is still nothing');
    }

    public function test_an_unreadable_package_json_is_not_zero(): void
    {
        file_put_contents($this->root.'/package.json', '{not json');
        $r = $this->run_('{"advisories": []}', exit: 0);
        $this->assertSame('unknown', $r['js']['state'], 'silence is not zero');
    }

    public function test_js_without_a_lock_file_is_not_checked_and_not_zero(): void
    {
        file_put_contents($this->root.'/package.json', '{"devDependencies": {"vite": "^8.0.0"}}');
        $r = $this->run_('{"advisories": []}', exit: 0);
        $this->assertSame('unknown', $r['js']['state']);
        $this->assertNull($r['js']['count']);
        $this->assertStringContainsString('НЕ ПЕРЕВІРЕНО', $r['js']['message']);
        $this->assertFalse(DependencyAudit::failing($r), 'a standing, named condition does not turn the build red');
        $this->assertSame('partial', DependencyAudit::verdict($r)[0], 'clean PHP with unchecked JS is not "ok"');
    }

    public function test_js_with_a_lock_file_is_read_from_npm_audit(): void
    {
        file_put_contents($this->root.'/package-lock.json', '{}');
        $npm = json_encode(['metadata' => ['vulnerabilities' => ['low' => 0, 'moderate' => 1, 'high' => 2, 'critical' => 0]]]);
        $r = DependencyAudit::run($this->root, [], new DateTimeImmutable('2026-10-19'), fn (array $c) => $c[0] === 'npm' ? [1, $npm] : [0, '{"advisories": []}']);

        $this->assertSame(3, $r['js']['count']);
        $this->assertSame('high', $r['js']['max']);
        $this->assertTrue(DependencyAudit::failing($r));
    }

    public function test_the_screen_shows_the_state_over_real_http(): void
    {
        $file = $this->root.'/result.json';
        config(['dependency-audit.result_file' => $file]);
        $user = User::factory()->fullAccess()->create();
        $get = fn () => $this->actingAs($user)->get('/admin/development')->assertOk()->getContent();

        $html = $get();
        $this->assertStringContainsString('data-dependencies="unknown"', $html, 'never run is not zero');
        $this->assertStringContainsString('ще ні разу не перевірено', $html);

        file_put_contents($file, json_encode($this->run_($this->advisories())));
        $html = $get();
        $this->assertStringContainsString('data-dependencies="holes"', $html);
        $this->assertStringContainsString('Заявлених дір: 2, найвища вага: high', $html);

        file_put_contents($file, json_encode($this->run_('{"advisories": []}', exit: 0)));
        $this->assertStringContainsString('data-dependencies="ok"', $get(), 'no JS dependencies and clean PHP: the screen can say ok');
        $this->assertStringContainsString('JS: залежностей немає.', $get());

        file_put_contents($this->root.'/package.json', '{"devDependencies": {"vite": "^8.0.0"}}');
        file_put_contents($file, json_encode($this->run_('{"advisories": []}', exit: 0)));
        $html = $get();
        $this->assertStringContainsString('data-dependencies="partial"', $html);
        $this->assertStringContainsString('PHP: заявлених дір 0', $html);

        file_put_contents($this->root.'/package-lock.json', '{}');
        $clean = DependencyAudit::run($this->root, [], new DateTimeImmutable('2026-10-19'), fn () => [0, '{"advisories": [], "metadata": {"vulnerabilities": {"low": 0, "moderate": 0, "high": 0, "critical": 0}}}']);
        file_put_contents($file, json_encode($clean));
        $this->assertStringContainsString('data-dependencies="ok"', $get());
    }
}
