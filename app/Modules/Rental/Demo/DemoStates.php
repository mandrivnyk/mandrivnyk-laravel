<?php

namespace App\Modules\Rental\Demo;

use App\Models\User;
use App\Modules\Customers\Etl\PhoneKey;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Actions\AnswerReplacement;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Actions\DispatchUnit;
use App\Modules\Rental\Actions\ExtendBooking;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\OfferReplacement;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Actions\RefundBooking;
use App\Modules\Rental\Actions\ReturnDeposit;
use App\Modules\Rental\Actions\SendBackUnit;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Actions\TransitionUnit;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\OfferAnswer;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingOffer;
use App\Modules\Rental\Pricing\RentalQuote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * P-212: puts the database into the states that nine owner-review cards ask a person to look at, and
 * takes them out again. Not a feature of the shop: a tool for a person, started by hand and never by
 * anything else.
 *
 * THE RULE. Every state is made by the real actions ({@see PinUnit}, {@see IssueUnit}, {@see TakeDeposit}...),
 * never by inserting rows. An action that refuses stops the whole run with the step named
 * ({@see DemoStateFailed}) and the single outer transaction takes back everything written so far.
 * Nothing is routed around a refusal.
 *
 * WHAT IS MINE. A client of its own (found by phone key AND the marker in `comment`), and the orders,
 * bookings, events, deposits and offers hanging off it. Nothing imported is read for writing: the
 * orders have no `legacy_id`, and the rollback refuses to run if one ever appears among them.
 *
 * THE FLEET IS NOT MINE. The units are the real ones; there are no others. The command takes only units
 * that are `ready` with no open occupancy, and writes down in the client's `comment` the status and
 * `updated_at` each of them had, the highest id of `fleet_unit_events` and of `occupancies`, and the time
 * it started. The rollback gives the units that status and `updated_at` back (a plain update: the one
 * place that must not go through {@see TransitionUnit}, because it undoes a transition instead of
 * making one) and deletes the events and the servicing rows written on them since.
 *
 * Not restored: the AUTO_INCREMENT counters of the tables touched. The next real row gets a larger id
 * than it would have had; no row's content differs.
 */
final class DemoStates
{
    public const MARKER = 'P-212 demo';

    public const CLIENT_NAME = 'Демо P-212 (прибирається командою)';

    public const CLIENT_PHONE = '+38 (000) 000-21-20';

    /** Units the plan needs: one per role below. */
    public const ROLES = [
        'written_off' => 'списана одиниця',
        'deposit_cash' => 'видана, застава готівкою на руках',
        'deposit_document' => 'видана, застава документом на руках',
        'deposit_returned' => 'видана, застава взята й повернута',
        'extended' => 'видана й продовжена',
        'dispatched' => 'відправлена поштою клієнтові (transit_out)',
        'sent_back' => 'видана, клієнт відправив назад (transit_back)',
    ];

    public function __construct(private readonly CarbonImmutable $today) {}

    public static function today(): self
    {
        return new self(\App\Modules\Rental\ShopTime::today());
    }

    /**
     * The plan, read-only. `blocked` is a sentence when the run cannot start, null when it can.
     *
     * @return array{product: ?CatalogueProduct, units: array<string, FleetUnit>, blocked: ?string, steps: list<array{card: string, text: string}>, from: string, to: string}
     */
    public function plan(): array
    {
        $from = $this->today->toDateString();
        $to = $this->today->addDays(2)->toDateString();
        $steps = $this->steps();
        $out = ['product' => null, 'units' => [], 'blocked' => null, 'steps' => $steps, 'from' => $from, 'to' => $to];

        if ($this->findClient() !== null) {
            $out['blocked'] = 'The demo client already exists: the states are in place. Roll back first (--rollback --apply).';

            return $out;
        }
        if (Client::query()->where('phone_key', PhoneKey::of(self::CLIENT_PHONE))->exists()) {
            $out['blocked'] = 'A client with the demo phone exists and is not ours; nothing is written.';

            return $out;
        }

        $best = null;
        foreach (CatalogueProduct::query()->with('tariff')->where('tracks_units', true)->where('is_rentable', true)->orderBy('id')->get() as $product) {
            if (! RentalQuote::for($product, $this->today, $this->today->addDays(2), 1.0)->isPriced()) {
                continue;
            }
            $free = $this->freeUnits($product);
            if ($free->count() >= count(self::ROLES) && ($best === null || $free->count() > $best[1]->count())) {
                $best = [$product, $free];
            }
        }
        if ($best === null) {
            $out['blocked'] = 'No priced rentable model with '.count(self::ROLES).' ready units that are not out; nothing is written.';

            return $out;
        }

        $out['product'] = $best[0];
        $out['units'] = array_combine(array_keys(self::ROLES), $best[1]->take(count(self::ROLES))->all());

        return $out;
    }

    /** Builds every state in one transaction. @return array{client: Client, orders: int} */
    public function apply(User $actor): array
    {
        $plan = $this->plan();
        if ($plan['blocked'] !== null) {
            throw new RuntimeException($plan['blocked']);
        }
        /** @var CatalogueProduct $product */
        $product = $plan['product'];
        /** @var array<string, FleetUnit> $u */
        $u = $plan['units'];
        $from = $plan['from'];
        $to = $plan['to'];

        return DB::transaction(function () use ($actor, $product, $u, $from, $to): array {
            $manifest = [
                'started_at' => now()->toDateTimeString(),
                'max_event_id' => (int) DB::table('fleet_unit_events')->max('id'),
                'max_occupancy_id' => (int) DB::table('occupancies')->max('id'),
                'units' => collect($u)->mapWithKeys(fn (FleetUnit $unit) => [$unit->id => [
                    'status' => $unit->status->value,
                    'updated_at' => $unit->getRawOriginal('updated_at'),
                ]])->all(),
            ];

            $client = null;
            $made = 0;
            $order = function (string $step, string $note = '') use ($actor, $product, $from, $to, &$client, &$made): array {
                $lines = [['product_id' => $product->id, 'date_from' => $from, 'date_to' => $to, 'quantity' => 1]];
                $created = $this->step($step, fn () => $client === null
                    ? app(CreateOrder::class)($actor, null, ['name' => self::CLIENT_NAME, 'phone' => self::CLIENT_PHONE], $lines)
                    : app(CreateOrder::class)($actor, $client->id, null, $lines));
                $made++;
                $client ??= Client::query()->findOrFail($created->order->customer_id);
                $booking = RentalBooking::query()->where('order_id', $created->order->id)->firstOrFail();

                return [$created->order, $booking];
            };
            $orderTo = fn (string $step, Order $o, OrderStatus ...$ladder) => collect($ladder)
                ->each(fn (OrderStatus $s) => $this->step($step, fn () => (new TransitionOrder)($o, $s, $actor)));
            /** An issued order: the ladder of the order, a pin, the issue. */
            $issued = function (string $step, FleetUnit $unit) use ($order, $orderTo, $actor): array {
                [$o, $b] = $order($step);
                $orderTo($step, $o, OrderStatus::Verbal, OrderStatus::Paid);
                $this->step($step.': pin', fn () => app(PinUnit::class)($b, $unit, $actor));
                $this->step($step.': issue', fn () => app(IssueUnit::class)($b, $unit, $actor));
                $orderTo($step, $o, OrderStatus::Issued);

                return [$o->fresh(), $b->fresh()];
            };

            // P-190
            $this->step('written off: unit', fn () => app(TransitionUnit::class)($u['written_off'], FleetUnitStatus::WrittenOff, $actor, 'Демо P-212: списання'));

            // P-168, P-188, P-152: a deposit on hand, in the three ways it ends
            [$o, ] = $issued('deposit cash', $u['deposit_cash']);
            $this->step('deposit cash: take', fn () => app(TakeDeposit::class)($o, DepositKind::Cash, $actor, $this->cash($o)));
            [$o, ] = $issued('deposit document', $u['deposit_document']);
            $this->step('deposit document: take', fn () => app(TakeDeposit::class)($o, DepositKind::Document, $actor, null, 'паспорт'));
            [$o, ] = $issued('deposit returned', $u['deposit_returned']);
            $deposit = $this->step('deposit returned: take', fn () => app(TakeDeposit::class)($o, DepositKind::Cash, $actor, $this->cash($o)));
            $this->step('deposit returned: return', fn () => app(ReturnDeposit::class)($deposit, $actor));

            // P-176
            [, $b] = $issued('extended', $u['extended']);
            $this->step('extended: extend', fn () => app(ExtendBooking::class)($b, CarbonImmutable::parse($to)->addDays(2), $actor, 'Демо P-212: клієнт просить ще два дні'));

            // P-195
            [$o, $b] = $order('dispatched');
            $orderTo('dispatched', $o, OrderStatus::Verbal, OrderStatus::Paid);
            $this->step('dispatched: dispatch', fn () => app(DispatchUnit::class)($b, $u['dispatched'], $actor, 'Демо P-212: Нова Пошта, відправлено клієнтові'));
            [, $b] = $issued('sent back', $u['sent_back']);
            $this->step('sent back: send back', fn () => app(SendBackUnit::class)($b, $u['sent_back'], $actor, 'Демо P-212: клієнт відправив назад'));

            // P-186, P-183: a force majeure cancellation with a part of the money already returned
            [, $b] = $order('force majeure');
            $offer = $this->step('force majeure: offer', fn () => app(OfferReplacement::class)($b, $actor, 'Демо P-212: інша модель того ж класу'));
            $this->step('force majeure: declined', fn () => app(AnswerReplacement::class)($offer, OfferAnswer::Declined, $actor));
            $half = max(floor(((float) $b->fresh()->total_price) / 2), 1.0);
            $this->step('force majeure: refund a part', fn () => app(RefundBooking::class)($b->fresh(), $actor, $half, 'Демо P-212: перша частина'));
            // P-186, P-183: the client backed out, no refund is allowed
            [, $b] = $order('client backed out');
            $this->step('client backed out: cancel', fn () => app(CancelBooking::class)($b, $actor, CancellationKind::Client, 'Демо P-212: клієнт передумав'));
            // P-187, P-188: an offer waiting for the client's answer, on an order where nothing is issued
            [, $b] = $order('open offer');
            $this->step('open offer: offer', fn () => app(OfferReplacement::class)($b, $actor, 'Демо P-212: інша модель того ж класу, чекаємо відповіді'));

            $client->comment = self::MARKER.': демонстраційний стан для перевірки екранів. Прибирається командою rental:demo-states --rollback --apply, не руками. Не редагувати.'
                ."\n".json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $client->save();

            return ['client' => $client, 'orders' => $made];
        });
    }

    /**
     * What the rollback would remove and restore.
     *
     * @return array{orders: int, bookings: int, units: array<int, array{status: string, updated_at: ?string}>}|null null when nothing is applied
     */
    public function rollbackPlan(): ?array
    {
        $client = $this->findClient();
        if ($client === null) {
            return null;
        }
        $orderIds = Order::query()->where('customer_id', $client->id)->pluck('id');

        return [
            'orders' => $orderIds->count(),
            'bookings' => RentalBooking::query()->whereIn('order_id', $orderIds)->count(),
            'units' => $this->manifest($client)['units'],
        ];
    }

    /** Takes the demo out and gives the units back the status and `updated_at` they had. @return array{orders: int, bookings: int, units: int}|null */
    public function rollback(): ?array
    {
        $client = $this->findClient();
        if ($client === null) {
            return null;
        }
        $m = $this->manifest($client);

        return DB::transaction(function () use ($client, $m): array {
            $orderIds = Order::query()->where('customer_id', $client->id)->pluck('id');
            if (Order::query()->whereIn('id', $orderIds)->whereNotNull('legacy_id')->exists()) {
                throw new RuntimeException('An imported order hangs off the demo client; nothing is removed.');
            }
            $bookingIds = RentalBooking::query()->whereIn('order_id', $orderIds)->pluck('id');
            $unitIds = array_map('intval', array_keys($m['units']));

            DB::table('rental_booking_refunds')->whereIn('booking_id', $bookingIds)->delete();
            DB::table('rental_booking_price_changes')->whereIn('booking_id', $bookingIds)->delete();
            DB::table('rental_booking_offers')->whereIn('booking_id', $bookingIds)->delete();
            DB::table('rental_booking_events')->whereIn('booking_id', $bookingIds)->delete();
            DB::table('occupancies')->whereIn('booking_id', $bookingIds)->delete();
            DB::table('occupancies')->where('id', '>', $m['max_occupancy_id'])->whereNull('booking_id')->whereIn('fleet_unit_id', $unitIds)->delete();
            
            DB::table('fleet_unit_events')->where('id', '>', $m['max_event_id'])->whereIn('fleet_unit_id', $unitIds)->delete();
            DB::table('deposits')->whereIn('order_id', $orderIds)->delete();
            DB::table('order_events')->whereIn('order_id', $orderIds)->delete();
            DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
            DB::table('rental_bookings')->whereIn('id', $bookingIds)->delete();
            DB::table('orders')->whereIn('id', $orderIds)->delete();
            DB::table('clients')->where('id', $client->id)->delete();

            foreach ($m['units'] as $id => $was) {
                DB::table('fleet_units')->where('id', $id)->update(['status' => $was['status'], 'updated_at' => $was['updated_at']]);
            }

            return ['orders' => $orderIds->count(), 'bookings' => $bookingIds->count(), 'units' => count($m['units'])];
        });
    }

    /** @return list<array{card: string, text: string}> */
    public function steps(): array
    {
        return [
            ['card' => 'P-190', 'text' => 'одна одиниця списана (TransitionUnit)'],
            ['card' => 'P-168, P-188, P-152', 'text' => 'три видані замовлення: застава готівкою на руках, застава документом на руках, застава взята й повернута (PinUnit, IssueUnit, TakeDeposit, ReturnDeposit)'],
            ['card' => 'P-176', 'text' => 'видане замовлення, продовжене один раз; змін ціни стає одна (ExtendBooking)'],
            ['card' => 'P-195', 'text' => 'одна річ відправлена поштою клієнтові (DispatchUnit, відкритий transit_out) і одна відправлена клієнтом назад (SendBackUnit, відкритий transit_back)'],
            ['card' => 'P-183, P-186', 'text' => 'бронь скасована форсмажором після відмови від заміни, з одним частковим поверненням грошей (OfferReplacement, AnswerReplacement, RefundBooking); бронь скасована за відмовою клієнта, повернення не дозволене (CancelBooking)'],
            ['card' => 'P-187, P-188', 'text' => 'бронь із пропозицією заміни, на яку клієнт ще не відповів, у замовленні, з якого нічого не видано (OfferReplacement)'],
        ];
    }

    private function cash(Order $order): float
    {
        $order = Order::query()->with('items.rentalBooking', 'deposits')->findOrFail($order->id);

        return app(TakeDeposit::class)->expectedFor($order) ?? 1000.0;
    }

    /** @template T @param \Closure():T $do @return T */
    private function step(string $name, \Closure $do): mixed
    {
        try {
            return $do();
        } catch (\Throwable $e) {
            throw DemoStateFailed::at($name, $e);
        }
    }

    /** @return Collection<int, FleetUnit> ready units of the model with no open occupancy of any cause, lowest id first */
    private function freeUnits(CatalogueProduct $product): Collection
    {
        return FleetUnit::query()->where('catalogue_product_id', $product->id)
            ->where('status', FleetUnitStatus::Ready->value)
            ->whereNotIn('id', DB::table('occupancies')->whereNull('actual_to')->whereNotNull('fleet_unit_id')->select('fleet_unit_id'))
            ->orderBy('id')->get();
    }

    private function findClient(): ?Client
    {
        return Client::query()->where('phone_key', PhoneKey::of(self::CLIENT_PHONE))
            ->where('comment', 'like', self::MARKER.'%')->first();
    }

    /** @return array{started_at: string, max_event_id: int, max_occupancy_id: int, units: array<int, array{status: string, updated_at: ?string}>} */
    private function manifest(Client $client): array
    {
        $json = substr((string) $client->comment, (int) strpos((string) $client->comment, "\n") + 1);
        $m = json_decode($json, true);
        if (! is_array($m) || ! isset($m['units'], $m['max_event_id'], $m['max_occupancy_id'])) {
            throw new RuntimeException('The demo client has no readable manifest in its comment; nothing is removed.');
        }

        return $m;
    }
}
