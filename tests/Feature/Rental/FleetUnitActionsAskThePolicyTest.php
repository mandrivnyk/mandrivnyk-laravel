<?php

namespace Tests\Feature\Rental;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PressesLikeTheBrowser;
use Tests\TestCase;

/**
 * P-238: the three `authorize()` calls of the fleet register (`writeOff` asks `update`, `inspect` asks
 * `inspect`, `reinstate` asks `reinstate`), pressed from the list's row.
 *
 * The same two statements as for the issuance screen ({@see BookingActionsAskThePolicyTest}): a user who
 * fails these abilities fails `viewAny` too (every method of FleetUnitPolicy but `delete` is
 * `hasFullAccess()`), and a role taken away while the page is open is answered 403 by Filament's
 * re-check on each Livewire request; so the buttons' own `authorize()` is only reachable by denying one
 * ability to a user who otherwise has the role.
 *
 * `writeOff` is also on the edit page's header; that page asks `update` itself on every request
 * (`canEdit`), so denying `update` closes the whole page and the list is the only place it can be shown.
 */
class FleetUnitActionsAskThePolicyTest extends TestCase
{
    use PressesLikeTheBrowser;
    use RefreshDatabase;

    private User $manager;

    private Location $location;

    private CatalogueProduct $tent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function unit(FleetUnitStatus $status): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => 'T-1', 'size' => null,
            'current_location_id' => $this->location->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} the context of `mountAction` and the form's data */
    private function scene(string $name): array
    {
        $row = fn (FleetUnit $u): array => ['table' => true, 'recordKey' => $u->getKey()];

        return match ($name) {
            'writeOff' => [$row($this->unit(FleetUnitStatus::Ready)), []],
            'inspect' => [$row($this->unit(FleetUnitStatus::Ready)), ['result' => 'cleaning', 'note' => 'mud']],
            'reinstate' => [$row($this->unit(FleetUnitStatus::WrittenOff)), ['reason' => 'знайшлася в підвалі']],
        };
    }

    /** @return array<string, array{0: string, 1: string}> the action and the ability it asks for */
    public static function actions(): array
    {
        return ['writeOff' => ['writeOff', 'update'], 'inspect' => ['inspect', 'inspect'], 'reinstate' => ['reinstate', 'reinstate']];
    }

    #[DataProvider('actions')]
    public function test_the_full_access_role_presses_and_it_does_something(string $name, string $ability): void
    {
        [$context, $data] = $this->scene($name);
        $page = Livewire::test(ListFleetUnits::class);
        $before = $this->fingerprint();

        $this->press($page, $name, [], $context, $data);

        $this->assertNotSame($before, $this->fingerprint(), "{$name}: pressed by the full-access role, the register wrote nothing, so the scene is dead");
    }

    #[DataProvider('actions')]
    public function test_a_role_taken_away_while_the_page_is_open_is_answered_403_before_the_action_is_looked_at(string $name, string $ability): void
    {
        [$context] = $this->scene($name);
        $page = Livewire::test(ListFleetUnits::class);
        $demoted = User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]);
        $before = $this->fingerprint();

        $this->actingAs($demoted);
        $this->assertFalse(auth()->user()->can('view', FleetUnit::query()->firstOrFail()), 'the user must really lack the role');

        $page->call('mountAction', $name, [], $context)->assertForbidden();

        $this->assertSame($before, $this->fingerprint(), "{$name}: the register wrote for a user without the role");
    }

    #[DataProvider('actions')]
    public function test_the_button_asks_the_policy_for_its_own_ability_and_a_refusal_writes_nothing(string $name, string $ability): void
    {
        [$context, $data] = $this->scene($name);
        $page = Livewire::test(ListFleetUnits::class);
        $before = $this->fingerprint();

        Gate::before(fn (User $user, string $asked): ?bool => $asked === $ability ? false : null);
        $this->assertTrue(Gate::allows('viewAny', FleetUnit::class), 'the page itself stays open: only one ability is denied');

        $this->press($page, $name, [], $context, $data);

        $this->assertSame($before, $this->fingerprint(), "{$name}: pressed with `{$ability}` denied, the register still wrote");
        $this->assertSame([], $page->get('mountedActions'), "{$name}: nothing may stay mounted when `{$ability}` is denied");
    }

    /** The action object itself with a real user and no double; see {@see BookingActionsAskThePolicyTest}. */
    #[DataProvider('actions')]
    public function test_the_action_object_itself_refuses_a_user_without_the_role_and_lets_the_full_access_one_through(string $name, string $ability): void
    {
        $unit = $this->unit(FleetUnitStatus::Ready);
        $action = fn () => FleetUnitResource::{$name.'Action'}()->record($unit);

        $this->actingAs(User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]));
        $this->assertFalse($action()->isAuthorized(), "{$name}: the action must carry the permission itself");

        $this->actingAs(User::factory()->staff()->create());
        $this->assertFalse($action()->isAuthorized(), "{$name}: no role is no access");

        $this->actingAs($this->manager);
        $this->assertTrue($action()->isAuthorized(), "{$name}: the full-access role is let through");
    }
}
