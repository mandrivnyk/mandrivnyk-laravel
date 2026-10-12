<?php

namespace Tests\Feature\Docs;

use App\Filament\Pages\Development;
use App\Models\User;
use App\Support\Docs\TaskDatesChoice;
use App\Support\Docs\TaskDatesRefresh;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/M-14-refresh-button.md: the screen used to say its commits were
 * stale and offer nothing to do about it.
 *
 * Two things these tests guard above all. The repository is never written to —
 * `docs/tasks/DATES.tsv` stays exactly as committed, because it is the file a
 * fresh machine relies on. And a container without git says so in words rather
 * than failing silently, which is checked by running with an empty PATH rather
 * than by pretending.
 */
class TaskDatesRefreshTest extends TestCase
{
    /** P-248: its full-access users were committed and never removed; they stood in the worker's database for whoever ran next (OrderEventsEtlTest counts users, AccessGuardsTest counts holders). */
    use RefreshDatabase;

    private string $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->target = storage_path('app/testing/task-dates-'.getmypid().'.tsv');
        @unlink($this->target);
    }

    protected function tearDown(): void
    {
        @unlink($this->target);

        parent::tearDown();
    }

    private function manager(): User
    {
        return User::factory()->fullAccess()->create();
    }

    public function test_without_git_the_button_says_so_instead_of_failing_silently(): void
    {
        $result = TaskDatesRefresh::run(
            base_path('tools/task-dates.sh'),
            $this->target,
            base_path(),
            'git-that-this-container-does-not-have',
        );

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('немає git', $result->message);
        $this->assertFileDoesNotExist($this->target, 'a run that could not start writes nothing');
    }

    public function test_a_missing_script_is_named_rather_than_swallowed(): void
    {
        $result = TaskDatesRefresh::run(base_path('tools/there-is-no-such-script.sh'), $this->target);

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('не знайдено', $result->message);
    }

    public function test_the_refresh_writes_beside_the_application_and_never_into_the_repository(): void
    {
        if (TaskDatesRefresh::git() === null) {
            $this->markTestSkipped('no git in this container: the image predates M-14');
        }

        $committed = base_path('docs/tasks/DATES.tsv');
        $before = is_file($committed) ? md5_file($committed) : null;

        $result = TaskDatesRefresh::run(base_path('tools/task-dates.sh'), $this->target);

        $this->assertTrue($result->ok, $result->message);
        $this->assertFileExists($this->target);

        $first = (string) strtok((string) file_get_contents($this->target), "\n");
        $this->assertMatchesRegularExpression('/^#\s*built\s+\S+\s+HEAD\s+[0-9a-f]+$/', $first);

        // M-14: the script writes one zone wherever it runs. The container is on UTC, so
        // without that the same instant would read two hours apart and pressing the button
        // would look like it made the data older.
        preg_match('/^#\s*built\s+(\S+)/', $first, $m);
        $expected = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Kyiv')))->format('P');
        $this->assertStringEndsWith($expected, $m[1], 'the stamp carries the script zone, not the container one');

        $this->assertSame(
            $before,
            is_file($committed) ? md5_file($committed) : null,
            'docs/tasks/DATES.tsv is a committed artefact and the button must not touch it'
        );
    }

    public function test_the_screen_reads_the_newer_of_the_two_files_and_names_it(): void
    {
        $dir = storage_path('app/testing/m14-'.getmypid());
        @mkdir($dir, 0775, true);
        $old = $dir.'/committed.tsv';
        $new = $dir.'/fresh.tsv';

        file_put_contents($old, "# built 2026-10-01T10:00:00+02:00 HEAD aaaaaaa\n");
        file_put_contents($new, "# built 2026-10-04T10:00:00+02:00 HEAD bbbbbbb\n");

        $this->assertSame($new, TaskDatesChoice::newer($old, $new)->path);
        $this->assertTrue(TaskDatesChoice::newer($old, $new)->fresh);

        // The committed file wins when it is the newer one, however recently the
        // other was written: the stamp decides, not the mtime.
        file_put_contents($old, "# built 2026-10-05T10:00:00+02:00 HEAD ccccccc\n");
        touch($new);
        $this->assertSame($old, TaskDatesChoice::newer($old, $new)->path);
        $this->assertFalse(TaskDatesChoice::newer($old, $new)->fresh);

        // A file that does not exist never wins.
        @unlink($new);
        $this->assertSame($old, TaskDatesChoice::newer($old, $new)->path);

        @unlink($old);
        @rmdir($dir);
    }

    public function test_the_label_is_the_path_relative_to_the_project(): void
    {
        $choice = TaskDatesChoice::newer(base_path('docs/tasks/DATES.tsv'), base_path('nope.tsv'));

        $this->assertSame('docs/tasks/DATES.tsv', $choice->label);
    }

    public function test_the_button_is_there_for_the_role_and_the_page_is_not_for_anyone_else(): void
    {
        $this->actingAs($this->manager());
        $this->get(Development::getUrl())->assertOk()->assertSee('Оновити дані про коміти');

        $this->actingAs(User::factory()->staff()->create());
        $this->get(Development::getUrl())->assertForbidden();
        $this->assertFalse(Development::canAccess());
    }

    public function test_without_the_role_the_refresh_itself_refuses(): void
    {
        $this->actingAs($this->manager());
        $component = Livewire::test(Development::class);

        $this->actingAs(User::factory()->staff()->create());

        $component->call('refreshDates')->assertForbidden();
    }
}
