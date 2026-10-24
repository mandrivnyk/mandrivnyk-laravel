<?php

namespace App\Modules\Orders\Messaging;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderNotice;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * P-382: the state of telling, kept as rows and read by queries, never by searching the words of a comment.
 *
 * The three things a manager needs to tell apart: told (`handed`: the call did not throw), could not (`failed`),
 * and not tried (`pending` left standing: the process died between the commit and the deferred work). The row is
 * promised in the transaction that writes the order ({@see self::promise()}), so "not tried" leaves a row and
 * does not look like "told". An order without any row and without a recorded language is one from before P-376:
 * the state does not apply to it, and it is neither counted as failed nor as told.
 *
 * {@see self::standing()} is the number for the screen. It reads "ok" only when no promise is open and no order
 * of P-376's kind (one with a recorded language) lacks rows; a promise older than {@see self::GRACE_MINUTES} is
 * "not tried", a younger one is "being sent". `unserved` counts as undelivered for the manager (nobody was told,
 * and he is who the telling is for) and not for the buyer (no address is not a fault).
 */
final class NoticeLedger
{
    /** The deferred work follows the response within seconds; five minutes is a process that is not coming back. */
    public const GRACE_MINUTES = 5;

    public static function promise(Order $order, OrderMoment $moment): void
    {
        foreach ($moment->recipients() as $recipient) {
            OrderNotice::query()->firstOrCreate(
                ['order_id' => $order->id, 'moment' => $moment->value, 'recipient' => $recipient->value],
                ['state' => NoticeState::Pending->value, 'created_at' => now()],
            );
        }
    }

    public static function settle(Order $order, OrderMoment $moment, Recipient $recipient, NoticeState $state, ?string $channel = null, ?string $failure = null): void
    {
        OrderNotice::query()->updateOrCreate(
            ['order_id' => $order->id, 'moment' => $moment->value, 'recipient' => $recipient->value],
            ['state' => $state->value, 'channel' => $channel, 'failure' => $failure, 'settled_at' => now()],
        );
    }

    /**
     * P-439: a letter of a visitor's action to an account could not be sent. The row has no order; it is a fact in the
     * same vocabulary (`failed`, the channel, the class of the exception) and is read by `customer_account_id`.
     * Not counted by {@see self::standing()}, which speaks of orders.
     */
    public static function failAccountLetter(CustomerAccount $account, string $moment, string $failure): void
    {
        OrderNotice::query()->create([
            'customer_account_id' => $account->getKey(),
            'moment' => $moment,
            'recipient' => Recipient::Customer->value,
            'state' => NoticeState::Failed->value,
            'channel' => 'mail',
            'failure' => $failure,
            'created_at' => now(),
            'settled_at' => now(),
        ]);
    }

    /** @return Builder<Order> orders where a channel threw, or nobody was there for the manager */
    public static function undeliveredOrders(): Builder
    {
        return Order::query()->whereHas('notices', fn (Builder $q) => $q
            ->where('state', NoticeState::Failed->value)
            ->orWhere(fn (Builder $q) => $q->where('state', NoticeState::Unserved->value)->where('recipient', Recipient::Manager->value)));
    }

    /** @return Builder<Order> orders with a promise still open, or of P-376's kind with no row at all */
    public static function unrecordedOrders(): Builder
    {
        return Order::query()->where(fn (Builder $q) => $q
            ->whereHas('notices', fn (Builder $n) => $n->where('state', NoticeState::Pending->value))
            ->orWhere(fn (Builder $q) => $q->whereNotNull('locale')->whereDoesntHave('notices')));
    }

    /**
     * @return array{undelivered: int, not_tried: int, being_sent: int, reading: string} reading is ok, undelivered or unknown
     */
    public static function standing(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $cutoff = $now->copy()->subMinutes(self::GRACE_MINUTES);

        // One query: the number sits on a list that is opened all day, and its cost is pinned by a test.
        $row = DB::selectOne(
            'select'
            ." (select count(distinct order_id) from order_notices where state = 'pending' and created_at <= ?) as stale,"
            ." (select count(distinct order_id) from order_notices where state = 'pending' and created_at > ?) as fresh,"
            .' (select count(*) from orders where locale is not null and not exists (select 1 from order_notices n where n.order_id = orders.id)) as bare,'
            ." (select count(distinct order_id) from order_notices where state = 'failed' or (state = 'unserved' and recipient = ?)) as undelivered",
            [$cutoff, $cutoff, Recipient::Manager->value],
        );

        $notTried = (int) $row->stale + (int) $row->bare;
        $beingSent = (int) $row->fresh;
        $undelivered = (int) $row->undelivered;

        return [
            'undelivered' => $undelivered,
            'not_tried' => $notTried,
            'being_sent' => $beingSent,
            // "ok" only with nothing open at all: a young promise is not yet a result.
            'reading' => ($notTried + $beingSent) > 0 ? 'unknown' : ($undelivered > 0 ? 'undelivered' : 'ok'),
        ];
    }
}
