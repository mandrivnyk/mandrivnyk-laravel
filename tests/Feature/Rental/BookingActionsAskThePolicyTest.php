<?php

namespace Tests\Feature\Rental;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Actions\DispatchUnit;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\OfferReplacement;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PressesLikeTheBrowser;
use Tests\TestCase;

/**
 * P-238: the fourteen `authorize()` calls of the issuance screen.
 *
 * What a plain "catalogue only user presses the button" test would prove: nothing. Every method of
 * RentalBookingPolicy that is not a hard `false` is `hasFullAccess()`, the same predicate as `viewAny`
 * that opens the page, so a user who fails `issue` already fails the page and never sees the button.
 * And the obvious way round it (the role is taken away while the page is open) is closed too: Filament
 * asks the resource again on every Livewire request (`CanAuthorizeResourceAccess::hydrate...`), so the
 * click of a demoted user is answered 403 before the action is looked at. The first test pins that real
 * closure, with a real user, and is the honest answer to "what keeps them out today".
 *
 * Today each `authorize()` is therefore behind a closed door, and is kept for the day the predicates
 * part (ADR 0028: the first "may do X but not Y"). What the second test proves is the wiring and nothing
 * more: for a full-access user with exactly one ability denied (`Gate::before`, only inside the test,
 * the policy classes are untouched) the button asks the policy for that ability by name, and a press
 * writes nothing. Remove an `authorize()` or point it at another ability and its case goes red.
 */
class BookingActionsAskThePolicyTest extends TestCase
{
    use PressesLikeTheBrowser;
    use RefreshDatabase;

    private User $manager;

    private Location $location;

    private CatalogueProduct $tent;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2030-02-06 10:00:00');
        $this->location = Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $this->tent->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 3, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    protected function tearDown(): void
    {
        try {
            CarbonImmutable::setTestNow();
        } finally {
            parent::tearDown();
        }
    }

    private function booking(BookingStatus $status = BookingStatus::Paid): RentalBooking
    {
        $client = DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $order = (new CreateOrder)($this->manager, $client, null, [['product_id' => $this->tent->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1]])->order;
        $booking = RentalBooking::where('order_id', $order->id)->sole();
        $booking->update(['status' => $status]);

        return $booking->fresh();
    }

    private function unit(string $no = 'T-1'): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no, 'size' => null,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>} the status filter of the
     *                                                                                                     list, the arguments and the context of `mountAction`, and the data of the modal's form
     */
    private function scene(string $name): array
    {
        $row = fn (RentalBooking $b): array => ['table' => true, 'recordKey' => $b->getKey()];

        switch ($name) {
            case 'issue':
                $b = $this->booking(BookingStatus::Paid);

                return ['paid', [], $row($b), ['unit_id' => $this->unit()->id]];
            case 'receive':
                $b = $this->booking(BookingStatus::Paid);
                app(IssueUnit::class)($b, $this->unit(), $this->manager);

                return ['issued', [], $row($b), []];
            case 'extend':
                $b = $this->booking(BookingStatus::Paid);
                app(IssueUnit::class)($b, $this->unit(), $this->manager);

                return ['issued', [], $row($b), ['date_to' => '2030-02-12', 'reason' => 'Клієнт подзвонив']];
            case 'cancel':
                $b = $this->booking(BookingStatus::Paid);

                return ['paid', [], $row($b), ['kind' => 'client', 'reason' => 'Поїздка скасована']];
            case 'cancelIssue':
                $b = $this->booking(BookingStatus::Paid);
                $unit = $this->unit();
                app(IssueUnit::class)($b, $unit, $this->manager);

                return ['issued', ['booking' => $b->id], [], ['unit_id' => $unit->id, 'reason' => 'Не та бронь']];
            case 'history':
                $b = $this->booking(BookingStatus::Paid);

                return ['paid', ['booking' => $b->id], [], []];
            case 'offer':
                $b = $this->booking(BookingStatus::Paid);

                return ['paid', [], $row($b), ['offered' => 'Намет на 4 особи']];
            case 'answer':
                $b = $this->booking(BookingStatus::Paid);
                app(OfferReplacement::class)($b, $this->manager, 'Намет на 4 особи');

                return ['paid', [], $row($b), ['answer' => 'declined']];
            case 'refund':
                $b = $this->booking(BookingStatus::Paid);
                app(CancelBooking::class)($b, $this->manager, CancellationKind::ForceMajeure, 'Форсмажор');

                return ['cancelled', [], $row($b), ['amount' => 700]];
            case 'dispatch':
                $b = $this->booking(BookingStatus::Paid);

                return ['paid', [], $row($b), ['unit_id' => $this->unit()->id]];
            case 'sendBack':
                $b = $this->booking(BookingStatus::Paid);
                $unit = $this->unit();
                app(IssueUnit::class)($b, $unit, $this->manager);

                return ['issued', [], $row($b), ['unit_id' => $unit->id]];
            case 'confirmArrival':
                $b = $this->booking(BookingStatus::Paid);
                $unit = $this->unit();
                app(DispatchUnit::class)($b, $unit, $this->manager);

                return ['paid', [], $row($b), ['unit_id' => $unit->id]];
            case 'pin':
                $b = $this->booking(BookingStatus::Paid);

                return ['paid', [], $row($b), ['unit_id' => $this->unit()->id]];
            case 'unpin':
                $b = $this->booking(BookingStatus::Paid);
                $unit = $this->unit();
                app(PinUnit::class)($b, $unit, $this->manager);

                return ['paid', [], $row($b), ['unit_id' => $unit->id]];
        }

        $this->fail("no scene for {$name}");
    }

    /** @return array<string, array{0: string}> one row per `->authorize()` of the issuance screen, in the order of the file */
    public static function actions(): array
    {
        $names = ['issue', 'receive', 'extend', 'cancel', 'cancelIssue', 'history', 'offer', 'answer', 'refund', 'dispatch', 'sendBack', 'confirmArrival', 'pin', 'unpin'];

        return array_combine($names, array_map(fn (string $n): array => [$n], $names));
    }

    #[DataProvider('actions')]
    public function test_the_full_access_role_presses_and_it_does_something(string $name): void
    {
        [$status, $arguments, $context, $data] = $this->scene($name);
        $page = Livewire::test(ListBookingIssuance::class)->filterTable('status', $status);
        $before = $this->fingerprint();

        $this->press($page, $name, $arguments, $context, $data, confirm: $name !== 'history');

        if ($name === 'history') {
            $page->assertActionMounted('history');
            $this->assertSame($before, $this->fingerprint(), 'reading the history writes nothing');

            return;
        }
        $this->assertNotSame($before, $this->fingerprint(), "{$name}: pressed by the full-access role, the screen wrote nothing, so the scene is dead");
    }

    #[DataProvider('actions')]
    public function test_a_role_taken_away_while_the_page_is_open_is_answered_403_before_the_action_is_looked_at(string $name): void
    {
        [$status, $arguments, $context, $data] = $this->scene($name);
        $page = Livewire::test(ListBookingIssuance::class)->filterTable('status', $status);
        $demoted = User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]);
        $before = $this->fingerprint();

        $this->actingAs($demoted);
        $this->assertFalse(auth()->user()->can('view', RentalBooking::query()->firstOrFail()), 'the user must really lack the role');

        $page->call('mountAction', $name, $arguments, $context)->assertForbidden();

        $this->assertSame($before, $this->fingerprint(), "{$name}: the screen wrote for a user without the role");
    }

    /** The ability each action asks for, as the policy names it. */
    public static function abilities(): array
    {
        $ability = ['history' => 'view', 'answer' => 'offer', 'dispatch' => 'dispatchUnit'];

        return array_map(fn (array $row): array => [$row[0], $ability[$row[0]] ?? $row[0]], self::actions());
    }

    #[DataProvider('abilities')]
    public function test_the_button_asks_the_policy_for_its_own_ability_and_a_refusal_writes_nothing(string $name, string $ability): void
    {
        [$status, $arguments, $context, $data] = $this->scene($name);
        $page = Livewire::test(ListBookingIssuance::class)->filterTable('status', $status);
        $before = $this->fingerprint();

        Gate::before(fn (User $user, string $asked): ?bool => $asked === $ability ? false : null);
        $this->assertTrue(Gate::allows('viewAny', RentalBooking::class), 'the page itself stays open: only one ability is denied');

        $this->press($page, $name, $arguments, $context, $data, confirm: $name !== 'history');

        $this->assertSame($before, $this->fingerprint(), "{$name}: pressed with `{$ability}` denied, the screen still wrote");
        $this->assertSame([], $page->get('mountedActions'), "{$name}: nothing may stay mounted when `{$ability}` is denied");
    }

    /**
     * The one proof with a real user and no double: the action object itself, asked whether the signed-in user
     * may run it, bypassing the page (which would answer 403 first). This is the guard as the button's own
     * `authorize()` writes it; a user without the role is refused and the full-access one is let through
     * (the permit side), so removing the call or pointing it at a hard `false` turns one of the two red.
     */
    #[DataProvider('actions')]
    public function test_the_action_object_itself_refuses_a_user_without_the_role_and_lets_the_full_access_one_through(string $name): void
    {
        $booking = $this->booking(BookingStatus::Paid);
        $action = fn () => BookingIssuanceResource::{$name.'Action'}()->record($booking);

        $this->actingAs(User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]));
        $this->assertFalse($action()->isAuthorized(), "{$name}: the action must carry the permission itself");

        $this->actingAs(User::factory()->staff()->create());
        $this->assertFalse($action()->isAuthorized(), "{$name}: no role is no access");

        $this->actingAs($this->manager);
        $this->assertTrue($action()->isAuthorized(), "{$name}: the full-access role is let through");
    }
}
