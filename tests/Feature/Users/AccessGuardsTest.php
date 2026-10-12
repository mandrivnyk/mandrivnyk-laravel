<?php

namespace Tests\Feature\Users;

use App\Access\AccessRefused;
use App\Access\Actions\AssignRole;
use App\Access\Actions\CreateRole;
use App\Access\Actions\DeleteRole;
use App\Access\Actions\RevokeAccess;
use App\Access\Actions\UpdateRole;
use App\Access\Power;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-248 / ADR 0031 items 5-7: the guards of access, proved in the ACTION (there is no screen yet).
 * Each is broken on purpose in the card's report: the built-in role edited and deleted, the last
 * holder of full access removed by another hand and by their own, a role raising itself, a user
 * deleted instead of revoked.
 */
class AccessGuardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The guard counts every holder of full access in the table. Rows left by a test that
        // commits (inside this transaction, rolled back with it) would be holders too.
        DB::table('users')->delete();
    }

    private function manager(): User
    {
        $role = (new CreateRole)(null, 'Менеджер', [Power::Clients, Power::Orders, Power::Rental, Power::Deposits, Power::Fleet]);

        return User::factory()->staff()->create(['role' => $role->code]);
    }

    public function test_the_built_in_role_cannot_be_edited(): void
    {
        $admin = User::factory()->fullAccess()->create();
        $built = Role::findOrFail('full_access');

        try {
            (new UpdateRole)($admin, $built, 'Інакше', [Power::Orders]);
            $this->fail('the built-in role was edited');
        } catch (AccessRefused) {
        }

        $this->assertSame('Повний доступ', $built->fresh()->name);
        $this->assertSame(Power::cases(), $built->fresh()->powers());
        $this->assertSame(0, DB::table('role_powers')->where('role', 'full_access')->count());
    }

    public function test_the_built_in_role_cannot_be_deleted_even_when_nobody_holds_it(): void
    {
        // nobody holds it, so the "somebody still holds it" refusal cannot be what answers
        $this->assertSame(0, User::query()->where('role', 'full_access')->count());

        try {
            (new DeleteRole)(null, Role::findOrFail('full_access'));
            $this->fail('the built-in role was deleted');
        } catch (AccessRefused $e) {
            $this->assertStringContainsString('Вбудовану', $e->getMessage());
        }

        $this->assertTrue(Role::whereKey('full_access')->exists());
    }

    public function test_a_role_somebody_holds_cannot_be_deleted_and_an_unused_one_can(): void
    {
        $admin = User::factory()->fullAccess()->create();
        $held = (new CreateRole)($admin, 'Зайнята', [Power::Orders]);
        User::factory()->staff()->create(['role' => $held->code]);
        $free = (new CreateRole)($admin, 'Вільна', [Power::Orders]);

        try {
            (new DeleteRole)($admin, $held);
            $this->fail('a role in use was deleted');
        } catch (AccessRefused) {
        }
        (new DeleteRole)($admin, $free);

        $this->assertTrue(Role::whereKey($held->code)->exists());
        $this->assertFalse(Role::whereKey($free->code)->exists());
    }

    public function test_a_custom_role_is_edited_by_full_access(): void
    {
        $admin = User::factory()->fullAccess()->create();
        $role = (new CreateRole)($admin, 'Стара', [Power::Orders]);

        (new UpdateRole)($admin, $role, 'Нова', [Power::Orders, Power::Clients]);

        $this->assertSame('Нова', $role->fresh()->name);
        $this->assertEqualsCanonicalizing([Power::Orders, Power::Clients], $role->fresh()->powers());
    }

    public function test_the_last_full_access_user_cannot_be_demoted_by_another_hand(): void
    {
        $first = User::factory()->fullAccess()->create();
        $second = User::factory()->fullAccess()->create();

        // two holders: one may go, and that is allowed
        (new AssignRole)($first, $second, 'catalogue_only');
        $this->assertSame('catalogue_only', $second->fresh()->role);

        // one holder left; a hand that has the right but is not itself a holder (no panel pass)
        $hand = User::factory()->create(['role' => 'full_access']);
        foreach ([
            fn () => (new AssignRole)($hand, $first, 'catalogue_only'),
            fn () => (new AssignRole)($hand, $first, null),
            fn () => (new RevokeAccess)($hand, $first),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('the last holder of full access was removed by another hand');
            } catch (AccessRefused) {
            }
            $this->assertSame('full_access', $first->fresh()->role, 'the refusal undoes the change');
            $this->assertTrue($first->fresh()->is_staff);
        }
    }

    public function test_the_last_full_access_user_cannot_take_it_from_themselves(): void
    {
        $only = User::factory()->fullAccess()->create();

        foreach ([
            fn () => (new AssignRole)($only, $only, 'catalogue_only'),
            fn () => (new AssignRole)($only, $only, null),
            fn () => (new RevokeAccess)($only, $only),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('the last holder of full access was removed');
            } catch (AccessRefused) {
            }
            $this->assertSame('full_access', $only->fresh()->role);
            $this->assertTrue($only->fresh()->is_staff);
        }
    }

    public function test_taking_a_power_from_the_only_fully_empowered_custom_role_is_refused_too(): void
    {
        $admin = User::factory()->fullAccess()->create();
        $all = (new CreateRole)($admin, 'Усе, але не вбудована', Power::cases());
        $holder = User::factory()->staff()->create(['role' => $all->code]);
        (new RevokeAccess)($holder, $admin); // the built-in holder goes; the custom full role now carries the system
        $this->assertTrue($holder->fresh()->hasFullAccess());

        try {
            (new UpdateRole)($holder, $all, 'Усе, але не вбудована', [Power::Orders]);
            $this->fail('the last full-access role was emptied');
        } catch (AccessRefused) {
        }

        $this->assertCount(8, $all->fresh()->powers());
    }

    public function test_with_nobody_in_charge_yet_the_guard_does_not_block_the_first_grant(): void
    {
        $fresh = User::factory()->staff()->create();

        (new AssignRole)(null, $fresh, 'full_access');

        $this->assertSame('full_access', $fresh->fresh()->role);
    }

    public function test_the_shell_cannot_remove_the_last_holder_either(): void
    {
        $only = User::factory()->fullAccess()->create();

        $this->artisan('user:staff', ['email' => $only->email, '--revoke' => true])->assertExitCode(1);
        $this->artisan('user:role', ['email' => $only->email, '--revoke' => true])->assertExitCode(1);

        $this->assertTrue($only->fresh()->is_staff);
        $this->assertSame('full_access', $only->fresh()->role);
    }

    public function test_a_role_does_not_raise_itself(): void
    {
        $manager = $this->manager();
        $built = Role::findOrFail('full_access');
        $own = Role::findOrFail($manager->role);

        foreach ([
            'give oneself full access' => fn () => (new AssignRole)($manager, $manager, 'full_access'),
            'add a power to one\'s own role' => fn () => (new UpdateRole)($manager, $own, $own->name, Power::cases()),
            'make a role of all powers' => fn () => (new CreateRole)($manager, 'Усе', Power::cases()),
            'revoke somebody' => fn () => (new RevokeAccess)($manager, User::factory()->fullAccess()->create()),
            'delete a role' => fn () => (new DeleteRole)($manager, $own),
        ] as $what => $attempt) {
            try {
                $attempt();
                $this->fail("a manager managed to {$what}");
            } catch (AuthorizationException) {
            }
        }

        $this->assertSame($own->code, $manager->fresh()->role);
        $this->assertCount(5, $own->fresh()->powers());
        $this->assertTrue($built->fresh()->is_builtin);
    }

    public function test_access_is_revoked_not_deleted(): void
    {
        $admin = User::factory()->fullAccess()->create();
        $leaver = $this->manager();

        (new RevokeAccess)($admin, $leaver);

        $leaver = $leaver->fresh();
        $this->assertNotNull($leaver, 'the row stays: the journals name this user');
        $this->assertNull($leaver->role);
        $this->assertFalse($leaver->is_staff);
        $this->assertSame([], $leaver->powers());
    }

    public function test_a_user_cannot_be_deleted(): void
    {
        $user = $this->manager();

        try {
            $user->delete();
            $this->fail('a user was deleted');
        } catch (AccessRefused) {
        }

        $this->assertTrue(User::whereKey($user->id)->exists());
    }
}
