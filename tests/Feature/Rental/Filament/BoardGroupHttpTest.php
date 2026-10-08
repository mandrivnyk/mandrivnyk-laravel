<?php

namespace Tests\Feature\Rental\Filament;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\BoardModelOrder;
use App\Modules\Rental\Models\BoardGroup;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-138: the four pages of the board-tabs resource (list, create, edit, model order) opened by a real
 * HTTP request, both ways: the full-access role gets 200, a user without `is_staff` and a staff user
 * with no role or the catalogue-only role get 403 on the very same URL. Opening writes nothing.
 */
class BoardGroupHttpTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> */
    private function urls(BoardGroup $group): array
    {
        return [
            'index' => BoardGroupResource::getUrl('index'),
            'create' => BoardGroupResource::getUrl('create'),
            'edit' => BoardGroupResource::getUrl('edit', ['record' => $group]),
            'models' => BoardGroupResource::getUrl('models'),
            'models, other tab' => BoardGroupResource::getUrl('models').'?tab=other',
        ];
    }

    public function test_the_full_access_role_opens_all_pages_and_opening_changes_nothing(): void
    {
        $group = BoardGroup::create(['name' => 'Намети', 'sort' => 1]);
        CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => false, 'fleet_capacity' => 2]);
        $before = [BoardGroup::count(), DB::table('catalogue_products')->get()->toJson(), DB::table('board_group_categories')->count()];

        $this->actingAs(User::factory()->fullAccess()->create());
        foreach ($this->urls($group) as $name => $url) {
            $this->get($url)->assertOk();
        }
        $this->assertTrue(BoardGroupResource::canAccess());
        $this->assertSame(BoardModelOrder::getUrl(), BoardGroupResource::getUrl('models'));

        $this->assertSame($before, [BoardGroup::count(), DB::table('catalogue_products')->get()->toJson(), DB::table('board_group_categories')->count()]);
        $this->assertSame('Намети', $group->fresh()->name);
    }

    public function test_everybody_else_gets_403_on_every_page(): void
    {
        $group = BoardGroup::create(['name' => 'Намети', 'sort' => 1]);
        $users = [
            'not staff' => User::factory()->create(),
            'not staff, full role' => User::factory()->create(['role' => UserRole::FullAccess]),
            'staff, no role' => User::factory()->staff()->create(),
            'staff, catalogue only' => User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]),
        ];

        foreach ($users as $who => $user) {
            $this->actingAs($user);
            foreach ($this->urls($group) as $name => $url) {
                $this->get($url)->assertForbidden();
            }
            if ($user->is_staff) {
                $this->assertFalse(BoardGroupResource::canAccess(), $who);
            }
        }
        $this->assertSame(1, BoardGroup::count());
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get(BoardGroupResource::getUrl('index'))->assertRedirect('/admin/login');
    }
}
