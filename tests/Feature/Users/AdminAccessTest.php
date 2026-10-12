<?php

namespace Tests\Feature\Users;

use App\Access\Power;
use App\Models\Role;
use App\Models\User;
use App\Modules\Rental\Filament\Pages\RentalCatalogue;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * docs/tasks/P-07-admin-access.md, ADR 0018: `App\Models\User::canAccessPanel()`
 * gates the admin panel (P-249: by holding a power of a role, no longer by a flag). Every assertion here
 * goes through a real HTTP request (`$this->get(...)`), deliberately, because
 * `Livewire::test()` skips the middleware stack that this card fixes — that
 * is exactly how the P-04 bug survived 175 green tests (see ADR 0018).
 */
class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_staff_user_can_open_the_admin_root(): void
    {
        $user = User::factory()->staff()->create();

        $response = $this->actingAs($user)->get('/admin');

        $response->assertOk();
    }

    public function test_a_non_staff_user_is_forbidden_from_the_admin_root(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/admin');

        $response->assertForbidden();
    }

    public function test_a_guest_is_redirected_to_the_login_page(): void
    {
        $response = $this->get('/admin');

        $response->assertRedirect('/admin/login');
    }

    public function test_a_freshly_created_user_does_not_have_admin_access_by_default(): void
    {
        $user = User::factory()->create();

        $this->assertFalse(Schema::hasColumn('users', 'is_staff'), 'P-249: there is no flag to grant');
        $this->assertFalse($user->canAccessPanel(filament()->getPanel('admin')));
    }

    /** P-249, the three cases of the card: a role with powers lets in; a role with none does not; no role does not. */
    public function test_a_role_with_powers_lets_in_a_role_without_any_does_not_and_neither_does_no_role(): void
    {
        $panel = filament()->getPanel('admin');
        $empty = Role::create(['code' => 'empty', 'name' => 'Порожня', 'is_builtin' => false]);
        $this->assertSame([], $empty->powers());

        $withPowers = User::factory()->create(['role' => 'catalogue_only']);
        $withEmptyRole = User::factory()->create(['role' => 'empty']);
        $withoutRole = User::factory()->create();

        $this->assertTrue($withPowers->canAccessPanel($panel));
        $this->assertFalse($withEmptyRole->canAccessPanel($panel));
        $this->assertFalse($withoutRole->canAccessPanel($panel));

        $this->actingAs($withPowers)->get('/admin')->assertOk();
        $this->actingAs($withEmptyRole)->get('/admin')->assertForbidden();
        $this->actingAs($withoutRole)->get('/admin')->assertForbidden();

        $empty->setPowers([Power::Catalogue]);
        $this->assertTrue($withEmptyRole->fresh()->canAccessPanel($panel), 'giving the role a power opens the door');
    }

    public function test_a_staff_user_can_open_the_catalogue_page(): void
    {
        $user = User::factory()->staff()->create();

        $response = $this->actingAs($user)->get(RentalCatalogue::getUrl());

        $response->assertOk();
    }

    public function test_a_non_staff_user_is_forbidden_from_the_catalogue_page(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(RentalCatalogue::getUrl());

        $response->assertForbidden();
    }

    public function test_a_staff_user_can_open_the_catalogue_category_resource(): void
    {
        $user = User::factory()->staff()->create();

        $response = $this->actingAs($user)->get(CatalogueCategoryResource::getUrl('index'));

        $response->assertOk();
    }

    public function test_a_non_staff_user_is_forbidden_from_the_catalogue_category_resource(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(CatalogueCategoryResource::getUrl('index'));

        $response->assertForbidden();
    }
}
