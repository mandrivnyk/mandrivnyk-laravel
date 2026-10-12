<?php

namespace Tests\Feature\Users;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-67 / ADR 0028: `user:role {email} {role?} {--revoke}`.
 */
class UserRoleCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_gives_a_role_and_that_is_the_panel_pass(): void
    {
        $user = User::factory()->create();
        $this->assertFalse($user->canAccessPanel(filament()->getPanel('admin')));

        $this->artisan('user:role', ['email' => $user->email, 'role' => 'full_access'])->assertExitCode(0);

        $this->assertSame('full_access', $user->fresh()->role);
        $this->assertTrue($user->fresh()->canAccessPanel(filament()->getPanel('admin')));
        $this->assertSame('full_access', DB::table('users')->where('id', $user->id)->value('role'));
    }

    public function test_revoke_removes_the_role(): void
    {
        User::factory()->fullAccess()->create(); // P-248: somebody else keeps full access, or the shell refuses
        $user = User::factory()->fullAccess()->create();

        $this->artisan('user:role', ['email' => $user->email, '--revoke' => true])->assertExitCode(0);

        $this->assertNull($user->fresh()->role);
        $this->assertFalse($user->fresh()->canAccessPanel(filament()->getPanel('admin')));
    }

    public function test_a_nonexistent_email_fails_with_a_clear_message(): void
    {
        $this->artisan('user:role', ['email' => 'nobody@example.com', 'role' => 'full_access'])
            ->expectsOutputToContain('No user found with email [nobody@example.com]')
            ->assertExitCode(1);
    }

    public function test_an_unknown_role_fails_and_changes_nothing(): void
    {
        $user = User::factory()->create();

        $this->artisan('user:role', ['email' => $user->email, 'role' => 'boss'])
            ->expectsOutputToContain('Unknown role [boss]')
            ->assertExitCode(1);

        $this->assertNull($user->fresh()->role);
    }
}
