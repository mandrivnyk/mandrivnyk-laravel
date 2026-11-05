<?php

namespace Tests\Feature\Users;

use App\Access\Power;
use App\Access\PowerLayout;
use App\Access\UnhomedAbility;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FindsAbilitiesAndScreens;
use Tests\TestCase;

/**
 * P-248 / ADR 0031 items 3-4: the guard of completeness. Every ability of every policy and every
 * screen with its own `canAccess` lives under exactly one power. A new one with no home stops the
 * build; it is not allowed by default and not forbidden by default.
 *
 * Measured 2026-10-12 when written: 6 policies, 41 abilities, 8 screens (P-258 adds a ninth, opened by full access only: {@see PowerLayout::fullAccessOnly()}).
 */
class PowerLayoutTest extends TestCase
{
    use FindsAbilitiesAndScreens;
    use RefreshDatabase;

    /** @return list<string> */
    private function allHomed(): array
    {
        return array_merge(...array_values(PowerLayout::homes()));
    }

    /**
     * P-258: the screens only full access opens live beside the eight powers, not in them. The guard
     * counts them as homed, so a screen of this kind cannot be left without a place either.
     *
     * @return list<string>
     */
    private function allHomedWithFullAccessOnly(): array
    {
        return array_merge($this->allHomed(), PowerLayout::fullAccessOnly());
    }

    public function test_the_powers_are_the_eight_of_the_adr_and_fit_a_short_code_column(): void
    {
        $this->assertSame(
            ['Клієнти та їхні дані', 'Замовлення', 'Прокат', 'Застави', 'Парк одиниць', 'Каталог', 'Наладка', 'Розробка'],
            array_map(fn (Power $p) => $p->label(), Power::cases()),
        );
        foreach (Power::values() as $code) {
            $this->assertLessThanOrEqual(16, strlen($code), 'role_powers.power is varchar(16)');
        }
        $this->assertSame(array_keys(PowerLayout::homes()), Power::values(), 'the layout has a place, possibly empty, for every power and for no other');
    }

    public function test_discovery_finds_the_policies_and_the_screens_it_is_meant_to(): void
    {
        $this->assertGreaterThanOrEqual(6, count($this->discoveredPolicies()));
        $this->assertGreaterThanOrEqual(41, count($this->discoveredAbilities()));
        $this->assertGreaterThanOrEqual(8, count($this->discoveredScreens()));
    }

    public function test_every_ability_has_a_home(): void
    {
        $homeless = array_values(array_diff($this->discoveredAbilities(), $this->allHomed()));

        $this->assertSame([], $homeless, 'An ability with no power: decide which power owns it in App\Access\PowerLayout::homes(). '
            .'It is neither allowed nor forbidden until you do.');
    }

    public function test_every_screen_has_a_home(): void
    {
        $homeless = array_values(array_diff($this->discoveredScreens(), $this->allHomedWithFullAccessOnly()));

        $this->assertSame([], $homeless, 'A screen with its own canAccess and no home: decide which power owns it in App\Access\PowerLayout::homes(), or, if only full access opens it, list it in PowerLayout::fullAccessOnly().');
    }

    public function test_every_home_names_something_that_exists(): void
    {
        $existing = array_merge($this->discoveredAbilities(), $this->discoveredScreens());

        $this->assertSame([], array_values(array_diff($this->allHomedWithFullAccessOnly(), $existing)), 'a home for an ability or a screen that is not there');
    }

    public function test_nothing_is_under_two_powers(): void
    {
        $all = $this->allHomedWithFullAccessOnly();

        $this->assertSame([], array_keys(array_filter(array_count_values($all), fn (int $n) => $n > 1)));
    }

    public function test_an_ability_with_no_home_is_neither_allowed_nor_forbidden_it_stops(): void
    {
        $policy = new class
        {
            public function brandNew(User $user): bool
            {
                return PowerLayout::grants($user, self::class, __FUNCTION__);
            }
        };

        foreach (['full access' => User::factory()->fullAccess()->create(), 'no role' => User::factory()->staff()->create()] as $who => $user) {
            try {
                $policy->brandNew($user);
                $this->fail("{$who}: an ability with no home was answered instead of stopping");
            } catch (UnhomedAbility $e) {
                $this->assertStringContainsString('brandNew', $e->getMessage());
            }
        }
    }

    public function test_a_screen_with_no_home_stops_the_same_way(): void
    {
        $this->expectException(UnhomedAbility::class);

        PowerLayout::opens(User::factory()->fullAccess()->create(), 'App\\Filament\\Pages\\NoSuchScreen');
    }

    public function test_the_forty_two_abilities_and_fourteen_screens_are_laid_out_without_remainder(): void
    {
        $abilities = array_filter($this->allHomed(), fn (string $item) => str_contains($item, '::'));
        $screens = array_filter($this->allHomed(), fn (string $item) => ! str_contains($item, '::'));

        $this->assertCount(42, $abilities); // P-426: + ClientPolicy::revokeClaim, under Clients
        $this->assertCount(14, $screens); // P-631: + BlogPostResource, under Setup; P-550: + StaticPageResource, under Setup; P-383: + NewProjectInstruction, under Development; P-354: + NovaPoshtaDirectoryScreen, under Setup; P-380: + HowItIsBuilt, under Development; P-516: + StockSyncSupplierResource, under Setup
        $this->assertSame([], array_diff($this->discoveredAbilities(), $abilities));
        $this->assertSame([], array_diff($this->discoveredScreens(), $screens, PowerLayout::fullAccessOnly()));
        $this->assertCount(3, PowerLayout::fullAccessOnly(), 'P-258/P-259/P-280: the roles screen, the users screen and the journals screen are the three that only full access opens');
    }

    public function test_the_layout_is_the_one_the_owner_confirmed(): void
    {
        $perPower = array_map('count', PowerLayout::homes());

        $this->assertSame([
            'clients' => 3,
            'orders' => 6,
            'rental' => 18,
            'deposits' => 3,
            'fleet' => 7,
            'catalogue' => 0,
            'setup' => 16,
            'development' => 3,
        ], $perPower, 'ADR 0031: a policy lives under the power named after its subject; the setup powers hold the status captions and the six setup screens; the board of bookings is rental');
    }

    public function test_each_policy_lives_wholly_under_the_power_named_after_what_it_guards(): void
    {
        $expected = [
            'App\\Modules\\Customers\\Policies\\ClientPolicy' => Power::Clients,
            'App\\Modules\\Orders\\Policies\\OrderPolicy' => Power::Orders,
            'App\\Modules\\Orders\\Policies\\OrderStatusLabelPolicy' => Power::Setup,
            'App\\Modules\\Rental\\Policies\\RentalBookingPolicy' => Power::Rental,
            'App\\Modules\\Rental\\Policies\\DepositPolicy' => Power::Deposits,
            'App\\Modules\\Rental\\Policies\\FleetUnitPolicy' => Power::Fleet,
        ];

        $this->assertEqualsCanonicalizing(array_keys($expected), $this->discoveredPolicies(), 'a new policy: say here which power it belongs to');
        foreach ($this->discoveredAbilities() as $ability) {
            [$class] = explode('::', $ability);
            $this->assertSame($expected[$class], PowerLayout::homeOf($ability), $ability);
        }
    }

    public function test_the_screens_are_where_the_adr_puts_them(): void
    {
        $screens = [
            'App\\Modules\\Rental\\Filament\\Pages\\OccupancyBoard' => Power::Rental,
            'App\\Modules\\Rental\\Filament\\Pages\\ShopSettings' => Power::Setup,
            'App\\Modules\\Rental\\Filament\\Pages\\ModelCapacityScreen' => Power::Setup,
            'App\\Modules\\Rental\\Filament\\Pages\\FleetModelMapScreen' => Power::Setup,
            'App\\Modules\\Rental\\Filament\\Pages\\LostDemandScreen' => Power::Setup,
            'App\\Modules\\Delivery\\Filament\\Pages\\NovaPoshtaDirectoryScreen' => Power::Setup,
            'App\\Modules\\Rental\\Filament\\Resources\\BoardGroups\\BoardGroupResource' => Power::Setup,
            'App\\Modules\\Rental\\Filament\\Resources\\BoardMarks\\BoardMarkResource' => Power::Setup,
            'App\\Modules\\Suppliers\\Filament\\Resources\\StockSyncSuppliers\\StockSyncSupplierResource' => Power::Setup,
            'App\\Modules\\Content\\Filament\\Resources\\StaticPages\\StaticPageResource' => Power::Setup,
            'App\\Modules\\Content\\Filament\\Resources\\BlogPosts\\BlogPostResource' => Power::Setup,
            'App\\Modules\\Content\\Filament\\Resources\\BlogPosts\\BlogPostResource' => Power::Setup,
            'App\\Filament\\Pages\\Development' => Power::Development,
            'App\\Filament\\Pages\\HowItIsBuilt' => Power::Development,
            'App\\Filament\\Pages\\NewProjectInstruction' => Power::Development,
        ];

        $this->assertEqualsCanonicalizing([...array_keys($screens), ...PowerLayout::fullAccessOnly()], $this->discoveredScreens());
        foreach ($screens as $screen => $power) {
            $this->assertSame($power, PowerLayout::homeOf($screen), $screen);
        }
    }
}
