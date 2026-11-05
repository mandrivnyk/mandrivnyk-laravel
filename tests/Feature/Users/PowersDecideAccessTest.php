<?php

namespace Tests\Feature\Users;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Access\PowerLayout;
use App\Enums\UserRole;
use App\Filament\Pages\Development;
use App\Models\Role;
use App\Models\User;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Filament\Resources\BoardMarks\BoardMarkResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use Tests\Concerns\FindsAbilitiesAndScreens;
use Tests\TestCase;

/**
 * P-248 / ADR 0031: a role is a set of powers, and every policy and screen answers by the power it
 * is homed under. The check goes through the real policies and the real `canAccess`, for a user
 * who really holds a role — not through a stand-in.
 *
 * Before P-248 every one of the 34 non-fixed abilities was `hasFullAccess()` and the 7 others were
 * `false`; the single user, full access, was allowed 34 abilities and 8 screens, a roleless user
 * and `catalogue_only` none. The first test pins exactly that, so the move from "a role" to "a set
 * of powers" is shown not to change anyone's access.
 */
class PowersDecideAccessTest extends TestCase
{
    use FindsAbilitiesAndScreens;
    use RefreshDatabase;

    /** Abilities that are `return false` for everybody, whatever the role holds (P-86, P-91, P-101, P-103). */
    private const NOBODY = [
        'App\Modules\Rental\Policies\RentalBookingPolicy::create',
        'App\Modules\Rental\Policies\RentalBookingPolicy::update',
        'App\Modules\Rental\Policies\RentalBookingPolicy::delete',
        'App\Modules\Rental\Policies\FleetUnitPolicy::delete',
        'App\Modules\Orders\Policies\OrderStatusLabelPolicy::create',
        'App\Modules\Orders\Policies\OrderStatusLabelPolicy::delete',
        'App\Modules\Orders\Policies\OrderStatusLabelPolicy::deleteAny',
    ];

    private function userWith(array $powers): User
    {
        $role = (new CreateRole)(null, 'Тестова', $powers);

        return User::factory()->staff()->create(['role' => $role->code]);
    }

    /** @return list<string> the abilities and screens this user is allowed, as `Class::method` / `Class` */
    private function allowedFor(User $user): array
    {
        $this->actingAs($user);
        $allowed = [];

        foreach ($this->discoveredAbilities() as $item) {
            [$class, $method] = explode('::', $item);
            $parameters = (new \ReflectionMethod($class, $method))->getParameters();
            $arguments = [$user];
            if (isset($parameters[1])) {
                $arguments[] = (new ReflectionClass($parameters[1]->getType()->getName()))->newInstanceWithoutConstructor();
            }
            if ((new $class)->$method(...$arguments)) {
                $allowed[] = $item;
            }
        }
        foreach ($this->discoveredScreens() as $screen) {
            if ($screen::canAccess()) {
                $allowed[] = $screen;
            }
        }
        sort($allowed);

        return $allowed;
    }

    /** @param list<Power> $powers */
    private function homedUnder(array $powers): array
    {
        $items = [];
        foreach ($powers as $power) {
            $items = array_merge($items, PowerLayout::homes()[$power->value]);
        }
        $items = array_values(array_diff($items, self::NOBODY));
        sort($items);

        return $items;
    }

    public function test_the_single_users_access_is_what_it_was_before_roles_became_rows(): void
    {
        $everything = array_values(array_diff(array_merge($this->discoveredAbilities(), $this->discoveredScreens()), self::NOBODY));
        sort($everything);

        $full = $this->allowedFor(User::factory()->fullAccess()->create());
        $this->assertCount(52, $full, '35 abilities (P-426: + ClientPolicy::revokeClaim) and 8 screens, as before, P-631 the blog pictures screen under Setup, P-550 the static pages screen under Setup, P-383 the instruction page and P-380 the page about how the project is built under Development, P-354 the directory screen under Setup, P-516 the suppliers screen under Setup, and the roles screen of P-258, the users screen of P-259 and the journals screen of P-280 (full access only)');
        $this->assertSame($everything, $full);

        $this->assertSame([], $this->allowedFor(User::factory()->staff()->create(['role' => UserRole::CatalogueOnly])), 'catalogue only: none of the 51, as before');
        $this->assertSame([], $this->allowedFor(User::factory()->staff()->create()), 'no role: none, as before');
    }

    public function test_the_built_in_role_holds_every_power_without_a_single_stored_row(): void
    {
        $role = Role::findOrFail('full_access');

        $this->assertTrue($role->is_builtin);
        $this->assertSame(Power::cases(), $role->powers());
        $this->assertSame(0, DB::table('role_powers')->where('role', 'full_access')->count(), 'a power added to the code tomorrow reaches it with no migration');
        $this->assertTrue(User::factory()->fullAccess()->create()->hasFullAccess());
    }

    public function test_catalogue_only_is_a_row_with_the_catalogue_power_alone(): void
    {
        $role = Role::findOrFail('catalogue_only');

        $this->assertFalse($role->is_builtin);
        $this->assertSame([Power::Catalogue], $role->powers());
        $this->assertSame('Лише каталог', $role->name);
        $this->assertFalse(User::factory()->staff()->create(['role' => 'catalogue_only'])->hasFullAccess());
    }

    public function test_each_power_alone_opens_exactly_what_it_owns(): void
    {
        foreach (Power::cases() as $power) {
            $this->assertSame(
                $this->homedUnder([$power]),
                $this->allowedFor($this->userWith([$power])),
                "a role holding only «{$power->label()}» must be allowed what that power owns, and nothing else",
            );
        }
    }

    public function test_the_manager_set_composes_and_gives_exactly_what_the_adr_says(): void
    {
        $manager = $this->userWith([Power::Clients, Power::Orders, Power::Rental, Power::Deposits, Power::Fleet]);
        $allowed = $this->allowedFor($manager);

        $this->assertSame($this->homedUnder([Power::Clients, Power::Orders, Power::Rental, Power::Deposits, Power::Fleet]), $allowed);
        $this->assertFalse($manager->hasFullAccess());
        $this->assertCount(3 + 6 + 14 + 1 + 3 + 6, $allowed, 'clients 3 (P-426: + revokeClaim), orders 6, rental 14 abilities + the board, deposits 3, fleet 6 (delete is for nobody)');

        foreach ([
            'App\Modules\Customers\Policies\ClientPolicy::view',
            'App\Modules\Orders\Policies\OrderPolicy::create',
            'App\Modules\Rental\Policies\RentalBookingPolicy::issue',
            'App\Modules\Rental\Policies\DepositPolicy::update',
            'App\Modules\Rental\Policies\FleetUnitPolicy::inspect',
            'App\Modules\Rental\Filament\Pages\OccupancyBoard',
        ] as $item) {
            $this->assertContains($item, $allowed);
        }
        foreach ([
            Development::class, ShopSettings::class, BoardMarkResource::class,
            'App\Modules\Orders\Policies\OrderStatusLabelPolicy::update',
            'App\Modules\Rental\Filament\Pages\ModelCapacityScreen',
            'App\Modules\Delivery\Filament\Pages\NovaPoshtaDirectoryScreen',
            'App\Modules\Rental\Filament\Pages\FleetModelMapScreen',
            'App\Modules\Rental\Filament\Pages\LostDemandScreen',
            'App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource',
        ] as $item) {
            $this->assertNotContains($item, $allowed, 'not catalogue, not setup, not development');
        }
    }

    public function test_over_real_http_a_manager_reaches_clients_orders_and_the_fleet_but_not_setup_or_development(): void
    {
        $this->actingAs($this->userWith([Power::Clients, Power::Orders, Power::Rental, Power::Deposits, Power::Fleet]));

        $this->get(ClientResource::getUrl('index'))->assertOk();
        $this->get(OrderResource::getUrl('index'))->assertOk();
        $this->get(FleetUnitResource::getUrl('index'))->assertOk();
        $this->get(ShopSettings::getUrl())->assertForbidden();
        $this->get(BoardMarkResource::getUrl('index'))->assertForbidden();
        $this->get(Development::getUrl())->assertForbidden();
    }

    public function test_over_real_http_a_role_without_clients_does_not_open_them_though_it_opens_orders(): void
    {
        $this->actingAs($this->userWith([Power::Orders]));

        $this->get(ClientResource::getUrl('index'))->assertForbidden();
        $this->get(OrderResource::getUrl('index'))->assertOk();
    }

    public function test_over_real_http_the_single_full_access_user_still_gets_everything(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $this->get(ClientResource::getUrl('index'))->assertOk();
        $this->get(OrderResource::getUrl('index'))->assertOk();
        $this->get(FleetUnitResource::getUrl('index'))->assertOk();
        $this->get(ShopSettings::getUrl())->assertOk();
        $this->get(Development::getUrl())->assertOk();
    }

    public function test_the_powers_of_a_user_cost_one_query_and_then_none(): void
    {
        $id = $this->userWith([Power::Orders, Power::Clients])->id;
        $user = User::findOrFail($id);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $user->powers();
        $user->holdsPower(Power::Orders);
        $user->hasFullAccess();
        PowerLayout::grants($user, 'App\\Modules\\Orders\\Policies\\OrderPolicy', 'view');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(1, $queries, 'one read of the role and its powers per request, whatever number of abilities is asked');
    }

    public function test_an_unknown_power_code_in_the_table_grants_nothing(): void
    {
        $user = $this->userWith([Power::Orders]);
        DB::table('role_powers')->insert(['role' => $user->role, 'power' => 'everything']);

        $this->assertSame([Power::Orders], User::find($user->id)->powers());
    }

    public function test_a_role_may_only_be_given_powers_the_program_knows(): void
    {
        $this->expectException(\ValueError::class);

        (new CreateRole)(null, 'Дивна', ['everything']);
    }
}
