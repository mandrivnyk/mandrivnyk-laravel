<?php

namespace App\Modules\Orders\Journal;

use App\Access\Journal\JournalEntry;
use App\Access\Journal\JournalSource;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Filament\OrderCardPresenter as P;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;

/**
 * P-280: the journal of orders for the screen of journals. The sentence is the one the card of the
 * order shows (transition, or the action's own words), with the note after it. 4 435 of its rows were
 * carried in from legacy and have no author (ADR 0029): they are the rows the screen hides until asked.
 */
final class OrderEventsSource implements JournalSource
{
    public const IMPORTED_ACTOR = 'невідомо: запис із легасі';

    public const NO_PERSON = 'без людини';

    public function key(): string
    {
        return 'orders';
    }

    public function tab(): string
    {
        return __('Замовлення');
    }

    public function model(): string
    {
        return OrderEvent::class;
    }

    public function importedCondition(): ?string
    {
        return 'legacy_id is not null';
    }

    public function kindColumn(): ?string
    {
        return 'type';
    }

    public function kinds(): array
    {
        $kinds = [];
        foreach (OrderEventType::cases() as $type) {
            $kinds[$type->value] = P::eventTypeLabel($type);
        }

        return $kinds;
    }

    public function searchColumns(): array
    {
        return ['note'];
    }

    public function entries(array $ids): array
    {
        $out = [];
        foreach (OrderEvent::query()->with(['actor', 'order:id,number,customer_id,channel,legacy_id', 'order.customer:id,name'])->whereKey($ids)->get() as $event) {
            $text = match (true) {
                $event->to_status === null => P::eventTypeLabel($event->type),
                $event->from_status === null => __('Створено зі статусом «:status»', ['status' => P::statusLabel($event->to_status)]),
                default => P::statusLabel($event->from_status).' → '.P::statusLabel($event->to_status),
            };
            if ($event->note !== null && $event->note !== '') {
                $text .= ' — '.$event->note;
            }

            $out[$event->id] = new JournalEntry(
                $this->key(), $event->id, $event->occurred_at,
                $event->actor?->name ?? self::withoutActor($event),
                $event->actor !== null,
                self::subject($event->order),
                $event->order === null ? null : OrderResource::getUrl('view', ['record' => $event->order->id]),
                $text, P::eventTypeLabel($event->type),
            );
        }

        return $out;
    }

    /**
     * P-342: an event of ours (not carried in from legacy) with no author on an order of the `site` channel of ours is the site's:
     * the storefront's request has no person behind it by design. Without that channel the old words stand.
     */
    private static function withoutActor(OrderEvent $event): string
    {
        if ($event->legacy_id !== null) {
            return self::IMPORTED_ACTOR;
        }

        return P::isSiteRequest($event->order) ? P::SITE_ACTOR : self::NO_PERSON;
    }

    /**
     * "Замовлення 1712", or, while an order of ours has no number (P-100), "Замовлення без номера · Іван": the
     * internal id is never put in the number's place (P-243), and a list of rows all saying "без номера" would
     * not tell the orders apart, so the client's name stands beside it. Load `order.customer` first.
     */
    public static function subject(?Order $order): string
    {
        if ($order === null) {
            return __('Замовлення вже видалене');
        }
        $number = P::numberLabel($order->number, long: false);

        return $number !== null ? __('Замовлення :number', ['number' => $number]) : __('Замовлення без номера').($order->customer?->name ? ' · '.$order->customer->name : '');
    }
}
