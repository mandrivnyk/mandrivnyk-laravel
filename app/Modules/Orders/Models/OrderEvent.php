<?php

namespace App\Modules\Orders\Models;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * docs/architecture/order-schema.md, "order_events" (ADR 0013): `actor_id`
 * is nullable for actions without a person. P-63: an event is an action
 * (`type`); the transition (`from_status` -> `to_status`) is its optional
 * part, and a CHECK keeps a `from_status` from standing without a target.
 * `legacy_actor_id` is a legacy employee (`wa_contact.id`), never a user.
 *
 * P-83: an event the application writes (`type = transition`) always has an
 * actor. This is a model rule, not a database constraint: 4 435 imported
 * events legitimately have none and are not touched.
 */
#[Fillable(['order_id', 'type', 'actor_id', 'legacy_actor_id', 'from_status', 'to_status', 'occurred_at', 'note', 'legacy_id'])]
class OrderEvent extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::saving(function (OrderEvent $event): void {
            if ($event->type === OrderEventType::Transition && $event->actor_id === null) {
                throw new LogicException('A transition event written by the application needs an actor (P-83).');
            }
            // P-168: a deposit is only ever taken, returned or withheld by a person.
            if (in_array($event->type, OrderEventType::deposit(), true) && $event->actor_id === null) {
                throw new LogicException('A deposit event needs an actor (P-168, ADR 0013).');
            }
            // P-183: an offer of other gear, its answer and a refund are facts of a person.
            if (in_array($event->type, [OrderEventType::OfferMade, OrderEventType::OfferAccepted, OrderEventType::OfferDeclined, OrderEventType::MoneyRefunded, OrderEventType::BookingCancelled], true) && $event->actor_id === null) {
                throw new LogicException('A force majeure event needs an actor (P-183, ADR 0013).');
            }
        });

        // P-220: the journal is history. A note our own people left is neither
        // corrected nor erased; the next note is the correction. Narrow on purpose:
        // the import still updates the comments it carries (`legacy_id` set).
        static::updating(function (OrderEvent $event): void {
            if ($event->getOriginal('type') === OrderEventType::Comment && $event->getOriginal('legacy_id') === null) {
                throw new LogicException('A note in the journal is not edited (P-220).');
            }
        });
        static::deleting(function (OrderEvent $event): void {
            if ($event->type === OrderEventType::Comment && $event->legacy_id === null) {
                throw new LogicException('A note in the journal is not deleted (P-220).');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'type' => OrderEventType::class,
            'from_status' => OrderStatus::class,
            'to_status' => OrderStatus::class,
            'occurred_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
