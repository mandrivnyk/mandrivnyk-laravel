<?php

namespace Tests\Feature\Users;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-07-admin-access.md: `php artisan user:staff {email} {--revoke}`
 * is the only sanctioned way to grant or take away admin panel access.
 */
class UserStaffCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_grants_access_to_an_existing_user(): void
    {
        $user = User::factory()->create();
        $this->assertFalse($user->fresh()->is_staff);

        $this->artisan('user:staff', ['email' => $user->email])
            ->assertExitCode(0);

        $this->assertTrue($user->fresh()->is_staff);
    }

    public function test_revoke_takes_access_away(): void
    {
        $user = User::factory()->staff()->create();
        $this->assertTrue($user->is_staff);

        $this->artisan('user:staff', ['email' => $user->email, '--revoke' => true])
            ->assertExitCode(0);

        $this->assertFalse($user->fresh()->is_staff);
    }

    public function test_a_nonexistent_email_fails_with_a_clear_message_and_nonzero_exit_code(): void
    {
        $this->artisan('user:staff', ['email' => 'nobody@example.com'])
            ->expectsOutputToContain('nobody@example.com')
            ->assertExitCode(1);
    }
}
