<?php

namespace Tests\Feature\Users;

use App\Access\DevLogin\DevLoginLink;
use App\Access\DevLogin\DevLoginLinks;
use App\Access\DevLogin\DevLoginPlace;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P-247: a one-time, 15-minute link into the admin without a password, issued by `dev:login-link` and
 * accepted by `/dev-login?t=…`, dev only. It bypasses authentication, so the tests prove the refusals as
 * hard as the entry: each ground of the place (database, environment) alone, the route's absence measured
 * by a real `route:list` in a child process, one use, expiry on the exact second, the token's absence from
 * the log, and that the role is the user's own and nothing more.
 */
class DevLoginLinkTest extends TestCase
{
    use RefreshDatabase;

    /** Runs the command and returns the token from the printed link. */
    private function issueFor(User $user): string
    {
        $this->assertSame(0, Artisan::call('dev:login-link', ['email' => $user->email]));
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('~/dev-login\?t=([A-Za-z0-9]{48})\s*$~', $output);
        preg_match('~/dev-login\?t=([A-Za-z0-9]{48})~', $output, $m);

        return $m[1];
    }

    public function test_the_command_issues_a_link_for_an_existing_user_and_stores_only_a_hash(): void
    {
        $user = User::factory()->fullAccess()->create();

        $token = $this->issueFor($user);

        $row = DB::table('dev_login_links')->first();
        $this->assertSame($user->id, (int) $row->user_id);
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $this->assertStringNotContainsString($token, json_encode($row));
        $this->assertNull($row->used_at);
        $this->assertSame(
            DevLoginLinks::LIFETIME_MINUTES,
            (int) round(now()->diffInMinutes(Carbon::parse($row->expires_at), false))
        );
        $this->assertSame(15, DevLoginLinks::LIFETIME_MINUTES);
    }

    public function test_an_unknown_user_is_refused_in_words_and_nothing_is_created(): void
    {
        $this->assertSame(0, User::count());

        $this->artisan('dev:login-link', ['email' => 'nobody@example.com'])
            ->expectsOutputToContain('користувача з поштою [nobody@example.com] немає')
            ->assertExitCode(1);

        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('dev_login_links')->count());
    }

    public function test_the_first_visit_lets_in_and_the_second_with_the_same_token_is_refused(): void
    {
        $user = User::factory()->fullAccess()->create();
        $token = $this->issueFor($user);

        $first = $this->get('/dev-login?t='.$token);
        $first->assertRedirect('/admin');
        $this->assertAuthenticatedAs($user);
        $this->get('/admin')->assertOk();

        // A fresh browser: no session, same link.
        $this->app['auth']->guard('web')->logout();
        $this->flushSession();
        $this->get('/dev-login?t='.$token)->assertForbidden();
        $this->assertGuest();
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_the_link_lives_to_the_last_second_and_dies_at_fifteen_minutes(): void
    {
        $user = User::factory()->fullAccess()->create();
        $this->travelTo(now()->startOfSecond());

        $alive = $this->issueFor($user);
        $dead = $this->issueFor($user);

        $this->travel(15 * 60 - 1)->seconds();
        $this->get('/dev-login?t='.$alive)->assertRedirect('/admin');

        $this->app['auth']->guard('web')->logout();
        $this->flushSession();
        $this->travel(1)->seconds();
        $this->get('/dev-login?t='.$dead)->assertForbidden();
        $this->assertGuest();
        $this->assertNull(DevLoginLink::where('token_hash', hash('sha256', $dead))->value('used_at'));
    }

    public function test_missing_malformed_and_unknown_tokens_are_refused(): void
    {
        User::factory()->fullAccess()->create();

        $this->get('/dev-login')->assertForbidden();
        $this->get('/dev-login?t=')->assertForbidden();
        $this->get('/dev-login?t[]=x')->assertForbidden();
        $this->get('/dev-login?t=short')->assertForbidden();
        $this->get('/dev-login?t='.str_repeat('a', 48))->assertForbidden();
        // The token in the path, or under another name, is not accepted.
        $this->get('/dev-login?token='.str_repeat('a', 48))->assertForbidden();
        $this->assertGuest();
    }

    public function test_an_entry_leaves_a_trace_of_when_whom_and_from_which_address(): void
    {
        $user = User::factory()->fullAccess()->create();
        $token = $this->issueFor($user);
        $this->travelTo(now()->addMinutes(3)->startOfSecond());

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/dev-login?t='.$token)->assertRedirect('/admin');

        $row = DevLoginLink::with('user')->firstOrFail();
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame($user->email, $row->user->email);
        $this->assertSame('203.0.113.7', $row->used_ip);
        $this->assertSame(now()->toDateTimeString(), $row->used_at->toDateTimeString());
    }

    public function test_the_role_is_not_raised_a_catalogue_only_user_stays_one(): void
    {
        $user = User::factory()->staff()->create();
        $token = $this->issueFor($user);

        $this->get('/dev-login?t='.$token)->assertRedirect('/admin');

        $this->assertAuthenticatedAs($user);
        $this->assertSame('catalogue_only', $user->fresh()->role);
        $this->assertFalse($user->fresh()->hasFullAccess());
        $this->get('/admin/orders')->assertForbidden();
        $this->get('/admin/clients')->assertForbidden();
    }

    public function test_a_user_without_a_role_enters_nothing_and_the_panel_still_refuses(): void
    {
        $user = User::factory()->create();
        $token = $this->issueFor($user);

        $this->get('/dev-login?t='.$token)->assertRedirect('/admin');

        $this->assertNull($user->fresh()->role);
        $this->get('/admin')->assertForbidden();
    }

    public function test_the_ordinary_login_page_is_untouched_and_does_not_mention_the_link(): void
    {
        $page = $this->get('/admin/login');

        $page->assertOk();
        $this->assertStringNotContainsString('dev-login', $page->getContent());
    }

    public function test_the_place_judges_each_ground_on_its_own(): void
    {
        $this->assertSame([], DevLoginPlace::refusals('mandrivnyk_app', 'local'));
        $this->assertSame([], DevLoginPlace::refusals('mandrivnyk_app_test_p247_test_2', 'testing'));

        $onlyDatabase = DevLoginPlace::refusals('mandrivnyk_app_prod', 'local');
        $this->assertCount(1, $onlyDatabase);
        $this->assertStringContainsString('mandrivnyk_app_prod', $onlyDatabase[0]);

        $onlyEnvironment = DevLoginPlace::refusals('mandrivnyk_app', 'production');
        $this->assertCount(1, $onlyEnvironment);
        $this->assertStringContainsString('production', $onlyEnvironment[0]);

        $this->assertCount(2, DevLoginPlace::refusals('mandrivnyk', 'production'));
        foreach (['prokat', 'mandrivnyk', 'mandrivnyk_app_live', ''] as $database) {
            $this->assertFalse(DevLoginPlace::databaseAllowed($database), $database);
        }
        foreach (['production', 'staging', ''] as $environment) {
            $this->assertFalse(DevLoginPlace::environmentAllowed($environment), $environment);
        }
    }

    public function test_the_command_refuses_on_a_foreign_database_even_where_the_environment_is_right(): void
    {
        $user = User::factory()->fullAccess()->create();
        config(['database.connections.'.config('database.default').'.database' => 'mandrivnyk_app_prod']);

        $this->artisan('dev:login-link', ['email' => $user->email])
            ->expectsOutputToContain('база (mandrivnyk_app_prod) не dev і не тестова')
            ->assertExitCode(1);

        $this->assertSame(0, DB::table('dev_login_links')->count());
    }

    public function test_the_command_refuses_in_a_foreign_environment_even_on_a_right_database(): void
    {
        $user = User::factory()->fullAccess()->create();
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('dev:login-link', ['email' => $user->email])
            ->expectsOutputToContain('оточення (production) не local і не testing')
            ->assertExitCode(1);

        $this->assertSame(0, DB::table('dev_login_links')->count());
    }

    public function test_the_guard_comes_before_the_user_is_looked_up(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('dev:login-link', ['email' => 'nobody@example.com'])
            ->expectsOutputToContain('Відмова: тут посилання входу не видається')
            ->assertExitCode(1);
    }

    public function test_the_second_line_the_controller_refuses_when_the_place_changed_under_a_registered_route(): void
    {
        $user = User::factory()->fullAccess()->create();
        $token = $this->issueFor($user);
        $this->app->detectEnvironment(fn () => 'production');

        $this->get('/dev-login?t='.$token)->assertNotFound();

        $this->assertGuest();
        $this->assertNull(DevLoginLink::firstOrFail()->used_at);
    }

    /** Measured, not read: a child process boots the real application and lists its routes. */
    private function routeNames(string $database, string $environment): array
    {
        $process = new Process(
            [PHP_BINARY, 'artisan', 'route:list', '--json'],
            base_path(),
            ['APP_ENV' => $environment, 'DB_DATABASE' => $database, 'APP_DEBUG' => 'false'],
            null,
            60
        );
        $process->mustRun();
        $routes = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        return array_column($routes, 'name');
    }

    public function test_the_route_exists_on_dev_and_on_a_test_database(): void
    {
        $this->assertContains('dev-login', $this->routeNames('mandrivnyk_app', 'local'));
        $this->assertContains('dev-login', $this->routeNames('mandrivnyk_app_test_p247', 'testing'));
    }

    public function test_the_route_is_not_registered_on_a_foreign_database(): void
    {
        foreach (['mandrivnyk_app_prod', 'mandrivnyk', 'prokat'] as $database) {
            $names = $this->routeNames($database, 'local');
            $this->assertNotContains('dev-login', $names, $database);
            $this->assertContains('filament.admin.auth.login', $names, 'the listing itself works');
        }
    }

    public function test_the_route_is_not_registered_in_a_foreign_environment(): void
    {
        foreach (['production', 'staging'] as $environment) {
            $names = $this->routeNames('mandrivnyk_app', $environment);
            $this->assertNotContains('dev-login', $names, $environment);
            $this->assertContains('filament.admin.auth.login', $names, 'the listing itself works');
        }
    }

    public function test_the_token_stays_out_of_the_log_even_when_the_entry_blows_up(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'p247log');
        config([
            'logging.default' => 'p247',
            'logging.channels.p247' => ['driver' => 'single', 'path' => $file, 'level' => 'debug'],
        ]);
        Log::forgetChannel('p247');

        $user = User::factory()->fullAccess()->create();
        $token = $this->issueFor($user);
        Event::listen(Login::class, fn () => throw new \RuntimeException('boom inside the entry'));

        $this->get('/dev-login?t='.$token)->assertStatus(500);

        $log = (string) file_get_contents($file);
        @unlink($file);
        $this->assertStringContainsString('boom inside the entry', $log, 'the exception was logged, so the check looks at something');
        $this->assertStringContainsString('DevLoginController', $log, 'the trace passes through the controller');
        $this->assertStringNotContainsString($token, $log);
        $this->assertStringNotContainsString(substr($token, 0, 15), $log, 'PHP prints the first 15 characters of a string argument');
        $this->assertStringNotContainsString('dev-login?t=', $log);
    }
}
