<?php

namespace Tests\Feature\Orders\Filament;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Actions\TakeOrderDeposit;
use App\Modules\Rental\Deposit\DepositTaking;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Filament\Resources\Deposits\Pages\ListDeposits;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\MakesDepositFixtures;
use Tests\Concerns\PressesLikeTheBrowser;
use Tests\TestCase;

/**
 * P-238: the five `Gate::authorize()` calls inside order and deposit actions (the sixth, in `EditOrder::mount()`, is reached by a real user
 * and held by EditOrderScreenTest::test_the_role_decides_in_both_directions) (`transition`, `leaveNote`,
 * `takeDeposit`, `returnDeposit` and `withholdDeposit`, the last two on the order's card and on the list
 * of deposits: one line each).
 *
 * Unlike the buttons of the issuance screen these actions carry no `->authorize()` of their own, so the
 * `Gate::authorize()` in the closure is the only check that stands between a mounted modal and the write
 * once the page has been let in. Same as there, the page lets in exactly the users who have the ability
 * (every method of OrderPolicy and DepositPolicy is `hasFullAccess()`), and a role taken away while the
 * page is open is answered 403 by Filament's re-check on each request. So the proof is by wiring: a user
 * with the role and exactly one ability denied presses, and the answer is 403 and nothing is written.
 */
class OrderActionsAskThePolicyTest extends TestCase
{
    use MakesDepositFixtures;
    use PressesLikeTheBrowser;
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->depositLocation();
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
    }

    private function order(): Order
    {
        $client = Client::create(['name' => 'Іван Петренко', 'phone' => '+38 (067) 123-4567', 'phone_key' => '671234567', 'source_site' => 'prokat']);
        $line = ['product_id' => $this->depositProduct('s1', ['used' => 3800])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1];
        $order = (new CreateOrder)($this->manager, $client->id, null, [$line])->order->fresh();

        return $this->markIssued($order);
    }

    /**
     * @return array{0: class-string, 1: array<string, mixed>, 2: string, 3: array<string, mixed>, 4: array<string, mixed>, 5: string}
     *                                                                                                                                 the page, its mount parameters, the action, its arguments, the form's data, and the ability asked
     */
    private function scene(string $case): array
    {
        $order = $this->order();
        $view = [ViewOrder::class, ['record' => $order->id]];

        switch ($case) {
            case 'transition':
                return [...$view, 'transition', ['status' => 'paid'], ['note' => null], 'transition'];
            case 'leaveNote':
                return [...$view, 'leaveNote', ['text' => 'Клієнт просив передзвонити'], [], 'leaveNote'];
            case 'takeDeposit':
                return [...$view, 'takeDeposit', [], ['kind' => 'cash', 'amount' => '3800'], 'update'];
            case 'returnAllDeposits':
                (new TakeOrderDeposit)($order, DepositTaking::CashAndDocument, $this->manager, 1900, 'Паспорт');

                return [...$view, 'returnAllDeposits', [], [], 'update'];
            case 'returnDeposit (card)':
                $deposit = (new TakeDeposit)($order, DepositKind::Cash, $this->manager, 3800);

                return [...$view, 'returnDeposit', ['deposit' => $deposit->id], [], 'update'];
            case 'withholdDeposit (card)':
                $deposit = (new TakeDeposit)($order, DepositKind::Cash, $this->manager, 3800);

                return [...$view, 'withholdDeposit', ['deposit' => $deposit->id], $this->withholdData(), 'update'];
            case 'returnDeposit (list)':
                $deposit = (new TakeDeposit)($order, DepositKind::Cash, $this->manager, 3800);

                return [ListDeposits::class, [], 'returnDeposit', [], [], 'update', ['table' => true, 'recordKey' => $deposit->getKey()]];
            case 'withholdDeposit (list)':
                $deposit = (new TakeDeposit)($order, DepositKind::Cash, $this->manager, 3800);

                return [ListDeposits::class, [], 'withholdDeposit', [], $this->withholdData(), 'update', ['table' => true, 'recordKey' => $deposit->getKey()]];
        }

        $this->fail("no scene for {$case}");
    }

    private function withholdData(): array
    {
        $product = CatalogueProduct::query()->firstOrFail();
        $product->update(['tracks_units' => true]);
        $unit = FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => 'T-1', 'size' => null,
            'current_location_id' => Location::query()->firstOrFail()->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);

        return ['returned_amount' => 3000, 'reason' => 'пошкоджено', 'unit_id' => $unit->id];
    }

    /** @return array<string, array{0: string}> */
    public static function cases(): array
    {
        $names = ['transition', 'leaveNote', 'takeDeposit', 'returnAllDeposits', 'returnDeposit (card)', 'withholdDeposit (card)', 'returnDeposit (list)', 'withholdDeposit (list)'];

        return array_combine($names, array_map(fn (string $n): array => [$n], $names));
    }

    #[DataProvider('cases')]
    public function test_the_full_access_role_presses_and_it_does_something(string $case): void
    {
        [$pageClass, $params, $name, $arguments, $data, , $context] = $this->scene($case) + [6 => []];
        $page = Livewire::test($pageClass, $params);
        $before = $this->fingerprint();

        $this->press($page, $name, $arguments, $context, $data);

        $this->assertNotSame($before, $this->fingerprint(), "{$case}: pressed by the full-access role, nothing was written, so the scene is dead");
    }

    #[DataProvider('cases')]
    public function test_a_role_taken_away_while_the_page_is_open_is_answered_403_before_the_action_is_looked_at(string $case): void
    {
        [$pageClass, $params, $name, $arguments, , , $context] = $this->scene($case) + [6 => []];
        $page = Livewire::test($pageClass, $params);
        $demoted = User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]);
        $before = $this->fingerprint();

        $this->actingAs($demoted);
        $this->assertFalse(auth()->user()->can('view', Order::query()->firstOrFail()), 'the user must really lack the role');

        $page->call('mountAction', $name, $arguments, $context)->assertForbidden();

        $this->assertSame($before, $this->fingerprint(), "{$case}: wrote for a user without the role");
    }

    #[DataProvider('cases')]
    public function test_the_action_asks_the_policy_for_its_own_ability_and_a_refusal_writes_nothing(string $case): void
    {
        [$pageClass, $params, $name, $arguments, $data, $ability, $context] = $this->scene($case) + [6 => []];
        $page = Livewire::test($pageClass, $params);
        $before = $this->fingerprint();

        Gate::before(fn (User $user, string $asked): ?bool => $asked === $ability ? false : null);
        $this->assertTrue(Gate::allows('view', Order::query()->firstOrFail()), 'the page itself stays open: only one ability is denied');

        $refused = false;
        try {
            $this->press($page, $name, $arguments, $context, $data);
            $page->assertForbidden();
            $refused = true;
        } catch (AuthorizationException) {
            $refused = true;
        } catch (HttpException $e) {
            $refused = $e->getStatusCode() === 403;
        } catch (ExpectationFailedException) {
            // answered something else than 403: $refused stays false and the assertion below says so
        }

        $this->assertSame($before, $this->fingerprint(), "{$case}: pressed with `{$ability}` denied, the screen still wrote");
        $this->assertTrue($refused, "{$case}: with `{$ability}` denied the answer must be a refusal (403), not a silent no-op");
    }

    /**
     * What the card draws, by the ability it asks. Not enforcement (the actions above refuse on their own):
     * it is what the person sees, so a button is not offered that would only answer 403. The three `@can` of
     * the card and the `Gate::allows('update')` of the deposit block (`can_act`).
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function drawn(): array
    {
        return [
            'update' => ['update', ['data-order-edit', 'data-deposit-take', 'data-deposit-return', 'data-deposit-withhold']],
            'transition' => ['transition', ['fi-orders-transition__button']],
            'leaveNote' => ['leaveNote', ['data-leave-note']],
        ];
    }

    #[DataProvider('drawn')]
    public function test_the_card_draws_a_control_only_for_the_ability_it_needs(string $ability, array $markers): void
    {
        $order = $this->order();
        (new TakeDeposit)($order, DepositKind::Cash, $this->manager, 3800);
        $url = OrderResource::getUrl('view', ['record' => $order]);

        $html = $this->get($url)->assertOk()->getContent();
        foreach ($markers as $marker) {
            $this->assertStringContainsString($marker, $html, "{$marker}: the full-access role must be offered it, or the case below proves nothing");
        }

        Gate::before(fn (User $user, string $asked): ?bool => $asked === $ability ? false : null);
        $html = $this->get($url)->assertOk()->getContent();
        foreach ($markers as $marker) {
            $this->assertStringNotContainsString($marker, $html, "{$marker}: drawn although `{$ability}` is denied");
        }
    }
}
