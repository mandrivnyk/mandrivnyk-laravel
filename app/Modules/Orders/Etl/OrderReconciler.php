<?php

namespace App\Modules\Orders\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Legacy\Etl\VanishedFromSource;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Rental\Etl\ReconciliationReport;
use App\Modules\Rental\Models\Location;
use Illuminate\Support\Facades\DB;

/**
 * `orders:verify` — P-59, docs/tasks/P-59-orders-etl.md, "Звірка". Every
 * expectation is built from legacy, never from what the importer wrote
 * (P-47: an expectation derived from the thing being checked cannot go red):
 * COUNTs and sums come from `LegacyOrderSource::aggregates()` — independent
 * SQL — and per-row expectations from the legacy rows themselves. The
 * app side is read with its own queries.
 *
 * Text (item names, comments) is compared with `LIKE BINARY`: the app
 * collation ignores diacritics (CLAUDE.md). Output: counts, sums and legacy
 * ids only — never a name, a comment, a phone or an address.
 */
class OrderReconciler
{
    public function __construct(private readonly LegacyOrderSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;
        $a = $this->legacy->aggregates();
        $orders = $this->legacy->orders();
        $items = $this->legacy->items();

        $report->info('-- Кількості --');
        $report->info('  (P-167) усі перевірки таблиць orders, order_items і order_events беруть лише рядки ETL: замовлення з legacy_id, їхні позиції й події; власні рядки (ADR 0029) не рахуються');
        $report->check('замовлень (COUNT)', $a['orders'], $this->migratedOrders()->where('site', 'prokat')->count());
        $report->check('замовлень з орендними позиціями', $a['rental_orders'], $this->migratedItems()->where('kind', 'rental')->distinct()->count('order_id'));
        $report->check(
            'замовлень без орендних позицій (з легасі: перенесені − з орендою)',
            (int) $a['orders'] - (int) $a['rental_orders'],
            $this->migratedOrders()->where('site', 'prokat')->whereNotExists(
                fn ($q) => $q->selectRaw('1')->from('order_items as i')->whereColumn('i.order_id', 'orders.id')->where('i.kind', 'rental')
            )->count(),
        );
        $report->check('позицій замовлень (COUNT)', $a['items'], $this->migratedItems()->count());
        $report->check('  з них орендних', $a['rental_items'], $this->migratedItems()->where('kind', 'rental')->count());
        $report->check('  з них продажу', $a['sale_items'], $this->migratedItems()->where('kind', 'sale')->count());
        $report->check('бронювань (COUNT)', $a['rental_items'], DB::table('rental_bookings')->whereNotNull('legacy_id')->count());
        $report->check('орендних позицій без бронювання', 0, $this->migratedItems()->where('kind', 'rental')->whereNull('rental_booking_id')->count());
        $report->check('позицій продажу з бронюванням', 0, $this->migratedItems()->where('kind', 'sale')->whereNotNull('rental_booking_id')->count());
        $report->check(
            'бронювань, на які не посилається жодна позиція',
            0,
            DB::table('rental_bookings as b')->whereNotNull('b.legacy_id')->whereNotExists(
                fn ($q) => $q->selectRaw('1')->from('order_items as i')->whereColumn('i.rental_booking_id', 'b.id')
            )->count(),
        );
        $report->check('замовлень без позицій', 0, $this->migratedOrders()->whereNotExists(
            fn ($q) => $q->selectRaw('1')->from('order_items as i')->whereColumn('i.order_id', 'orders.id')
        )->count());

        $report->info('-- Позиції без відповідника в каталозі (порожній ключ) --');
        $this->checkUnlinked($report, $items);

        $report->info('-- Відбір: deleted і refunded не перенесені --');
        $excludedIds = $this->legacy->excludedOrderIds();
        $report->check('виключених у легасі (deleted + refunded)', $a['excluded'], count($excludedIds));
        $present = 0;
        foreach (array_chunk($excludedIds, 500) as $chunk) {
            $present += DB::table('orders')->whereIn('legacy_id', $chunk)->count();
        }
        $report->check('виключених, що трапилися в застосунку', 0, $present);

        // P-331: an order the source no longer selects (any reason: deleted, refunded, out of scope) is
        // named here, in both directions the card cares about. The COUNT lines above say that numbers
        // differ; this says which orders. The importer never removes them; the owner decides.
        $selected = $orders->pluck('id');
        $vanished = VanishedFromSource::ids($this->migratedOrders()->where('site', 'prokat')->pluck('legacy_id'), $selected);
        $report->check('перенесених замовлень, яких легасі вже не віддає (мають лишатися 0)', 0, count($vanished));
        if ($vanished !== []) {
            $report->info('  '.VanishedFromSource::line('замовлення, shop_order.id', $vanished));
        }

        $report->check('перенесених, де number ≠ legacy_id (P-98)', 0, $this->migratedOrders()->whereColumn('number', '<>', 'legacy_id')->count());

        $report->info('-- Гроші --');
        $report->check('сума total_amount', $a['total'], $this->sum('orders', 'total_amount'));
        $report->check('сума discount_amount', $a['discount'], $this->sum('orders', 'discount_amount'));
        $report->check('замовлень зі знижкою', $a['discounted_orders'], $this->migratedOrders()->where('discount_amount', '<>', 0)->count());
        $report->check('сума shipping_amount', $a['shipping'], $this->sum('orders', 'shipping_amount'));
        $report->check('сума позицій (price × quantity)', $a['items_sum'], $this->sum('order_items', 'total_price'));
        $report->check('сума total_price бронювань (rental_price × quantity)', $a['bookings_sum'], $this->sum('rental_bookings', 'total_price'));
        $report->check('сума unit_price бронювань (rental_price)', $a['unit_sum'], $this->sum('rental_bookings', 'unit_price'));
        $report->check('валюта: замовлень не в UAH, якщо в легасі всі UAH', 0, $this->migratedOrders()->where('currency', '<>', 'UAH')->count());

        $report->info('-- Застава: невідома, а не нульова --');
        $report->check('бронювань із відомою заставою (число)', $a['deposit_known'], DB::table('rental_bookings')->whereNotNull('legacy_id')->whereNotNull('deposit_amount')->count());
        $report->check('бронювань із невідомою заставою (null)', $a['deposit_unknown'], DB::table('rental_bookings')->whereNotNull('legacy_id')->whereNull('deposit_amount')->count());
        $report->check('  з них рядки V1 (легасі)', $a['deposit_v1'], $this->v1InApp($items));
        $report->check('бронювань із заставою рівно 0 (легасі нуля не каже ніколи)', 0, DB::table('rental_bookings')->whereNotNull('legacy_id')->where('deposit_amount', 0)->count());
        $report->check('сума відомих застав', $a['deposit_known_sum'], $this->sum('rental_bookings', 'deposit_amount'));

        $report->info('-- Статус, знижка, події --');
        $report->check('замовлень не в статусі returned', 0, $this->migratedOrders()->where('status', '<>', OrderStatus::Returned->value)->count());
        $report->check('бронювань не в статусі returned', 0, DB::table('rental_bookings')->whereNotNull('legacy_id')->where('status', '<>', 'returned')->count());
        $report->check('замовлень із discount_reason (має бути порожнім)', 0, $this->migratedOrders()->whereNotNull('discount_reason')->count());
        $report->check('замовлень без події створення', 0, $this->migratedOrders()->whereNotExists(
            fn ($q) => $q->selectRaw('1')->from('order_events as e')->whereColumn('e.order_id', 'orders.id')->where('e.type', OrderEventType::Create->value)
        )->count());
        $report->check('подій з актором', 0, $this->migratedEvents()->whereNotNull('actor_id')->count());
        $this->checkEvents($report, $a);

        $report->info('-- Локація --');
        $locations = Location::where('role', 'customer')->pluck('id');
        $report->check('локацій customer (одна)', 1, $locations->count());
        $report->check(
            'бронювань, де видача чи повернення не на цій локації',
            0,
            DB::table('rental_bookings')->whereNotNull('legacy_id')->where(
                fn ($q) => $q->whereNotIn('pickup_location_id', $locations)->orWhereNotIn('return_location_id', $locations)
            )->count(),
        );

        $report->info('-- Клієнт --');
        $report->check('замовлень без контакта в легасі', 0, $a['orders_without_contact']);
        $links = ClientLegacyLink::where('source', ClientSource::Prokat->value)->pluck('client_id', 'legacy_contact_id');
        $noLink = $orders->filter(fn ($o) => $o->contact_id === null || ! isset($links[(int) $o->contact_id]))->pluck('id')->map(fn ($i) => (int) $i)->all();
        $report->check('контактів замовлень без походження в клієнтах (P-55)', 0, count($noLink));
        if ($noLink !== []) {
            $report->info('  замовлення без клієнта, legacy_id: '.implode(', ', $noLink));
        }
        $expectedClients = $orders->map(fn ($o) => $links[(int) $o->contact_id] ?? null)->filter()->unique()->count();
        $report->check('різних клієнтів у замовленнях (з легасі через походження)', $expectedClients, $this->migratedOrders()->distinct()->count('customer_id'));
        $report->check('різних контактів у замовленнях (легасі COUNT DISTINCT)', $a['contacts'], $orders->pluck('contact_id')->unique()->count());
        $report->check(
            'замовлень, де клієнт не той, що за походженням контакта',
            0,
            $this->wrongCustomer($orders, $links),
        );
        $report->check(
            'замовлень, чий customer_id не існує в clients',
            0,
            $this->migratedOrders()->whereNotExists(fn ($q) => $q->selectRaw('1')->from('clients')->whereColumn('clients.id', 'orders.customer_id'))->count(),
        );

        $report->info('-- Значення, позиція за позицією --');
        $this->checkOrders($report, $orders);
        $this->checkDelivery($report);
        $this->checkItems($report, $items);

        $report->info('-- Не рахується --');
        $report->info('  зайнятість (occupancies) і події бронювань для історії не створюються: транзиту й обслуговування в легасі немає');
        $report->info('  застава видачі (deposits, P-42) не створюється: для історії її немає');

        return $report;
    }

    /**
     * P-63. The expectation is legacy's own: `eventAggregates()` is separate
     * SQL over `shop_order_log` with the rule `action_id <> ''`, and per-row
     * values come from `events()`; nothing is derived from `order_events`
     * (P-47). Rows with an empty `action_id` are the letters Shop-Script
     * logged about itself; they are counted, and shown to be absent.
     * Output: counts and legacy ids only; note text is compared with
     * `LIKE BINARY` and never printed.
     *
     * @param  array<string, mixed>  $a  `aggregates()` (orders count)
     */
    private function checkEvents(ReconciliationReport $report, array $a): void
    {
        $e = $this->legacy->eventAggregates();
        $events = $this->legacy->events();
        $ours = fn () => $this->migratedEvents();

        $report->info('-- Події (shop_order_log) --');
        $report->info(sprintf('  рядків журналу в межах: %d; листів (action_id порожній, не переносяться): %d; подій (action_id непорожній): %d', $e['log_rows'], $e['mail_rows'], $e['events']));
        $report->check('рядків журналу = листи + події (легасі)', $e['log_rows'], $e['mail_rows'] + $e['events']);
        $report->check('подій усього (легасі: action_id <> \'\')', $e['events'], $ours()->count());
        // P-222: `$ours()` now holds only events WITH a legacy_id, so `whereNull('legacy_id')` on it
        // would be 0 = 0 whatever happened. The check watches the importer's own fault instead: an
        // event on a migrated order with no legacy_id AND no author. Ours always carry `actor_id`
        // (LeaveOrderNote); the importer's never do (see the "подій з актором" check).
        $report->check('подій без legacy_id і без автора (подія ETL втратила legacy_id)', 0, $this->migratedOrderEventsAnyOrigin()->whereNull('order_events.legacy_id')->whereNull('order_events.actor_id')->count());
        $report->check('подій із легасі, яких у нас немає за legacy_id (за рядками журналу)', 0, $this->missingEvents($events));
        $report->check('подій з перенесеного листа (note починається з розмітки листа)', 0, $ours()->whereRaw("note LIKE BINARY '<i class=\"icon16 email%'")->count());
        $report->check('орендних замовлень, де рядків create не рівно один (легасі)', 0, $e['orders_without_one_create']);

        $report->check('  з переходом', $e['with_transition'], $ours()->whereNotNull('to_status')->count());
        $report->check('  без переходу', $e['without_transition'], $ours()->whereNull('to_status')->count());
        $report->check('  from_status без to_status (CHECK не має пропустити)', 0, $ours()->whereNotNull('from_status')->whereNull('to_status')->count());
        $report->check('подій з legacy_actor_id (співробітники, wa_contact.is_user)', $e['staff_rows'], $ours()->whereNotNull('legacy_actor_id')->count());
        $report->check('подій без legacy_actor_id (клієнти й без контакта)', $e['client_rows'] + $e['no_contact_rows'], $ours()->whereNull('legacy_actor_id')->count());
        $report->check('подій без контакта в легасі (кожна подія має актора)', 0, $e['no_contact_rows']);
        $report->check('подій з actor_id (користувачів під історичних акторів не заводимо)', 0, $ours()->whereNotNull('actor_id')->count());

        foreach (OrderEventType::cases() as $type) {
            $report->check("  подій типу {$type->value}", $e['by_type'][$type->value] ?? 0, $ours()->where('type', $type->value)->count());
        }
        $known = array_map(fn ($t) => $t->value, OrderEventType::cases());
        $report->check('подій невідомого типу в легасі', 0, array_sum(array_diff_key($e['by_type'], array_flip($known))));

        $report->info('-- Події: зіставлення статусів, пара за парою --');
        $expectedTransitions = [];
        foreach ($e['pairs'] as $pair => $n) {
            [$before, $after] = explode('>', $pair, 2);
            $t = LegacyOrderStates::transition($before, $after);
            if ($t !== null) {
                $key = ($t[0]?->value ?? '∅').' → '.$t[1]->value;
                $expectedTransitions[$key] = ($expectedTransitions[$key] ?? 0) + $n;
            }
        }
        $actual = [];
        foreach ($ours()->whereNotNull('to_status')->selectRaw('from_status f, to_status t, COUNT(*) n')->groupBy('from_status', 'to_status')->get() as $row) {
            $actual[($row->f ?? '∅').' → '.$row->t] = (int) $row->n;
        }
        $keys = array_unique(array_merge(array_keys($expectedTransitions), array_keys($actual)));
        sort($keys);
        foreach ($keys as $key) {
            $report->check("  перехід {$key}", $expectedTransitions[$key] ?? 0, $actual[$key] ?? 0);
        }

        $report->info('-- Події створення: виправлені, не продубльовані --');
        $report->check('подій type = create (одна на замовлення)', $a['orders'], $ours()->where('type', 'create')->count());
        $report->check('подій створення не з to_status = request', 0, $ours()->where('type', 'create')->where(fn ($q) => $q->whereNull('to_status')->orWhere('to_status', '<>', OrderStatus::Request->value))->count());
        $report->check('подій створення з to_status = returned (було до P-63)', 0, $ours()->where('type', 'create')->where('to_status', OrderStatus::Returned->value)->count());
        $report->check('подій створення з from_status', 0, $ours()->where('type', 'create')->whereNotNull('from_status')->count());
        $report->check('подій створення, де order_id має більше однієї', 0, $ours()->where('type', 'create')->selectRaw('order_id')->groupBy('order_id')->havingRaw('COUNT(*) > 1')->get()->count());

        $report->info('-- Події: рядок за рядком, примітки побайтово --');
        $mismatched = [];
        $textRows = 0;
        $appByLegacy = DB::table('order_events as ev')->join('orders as r', 'r.id', '=', 'ev.order_id')
            ->whereNotNull('ev.legacy_id')
            ->select('ev.legacy_id as event_legacy_id', 'r.legacy_id as order_legacy_id', 'ev.type', 'ev.actor_id', 'ev.legacy_actor_id', 'ev.from_status', 'ev.to_status', 'ev.occurred_at', 'ev.note')
            ->get()->keyBy(fn ($r) => (int) $r->event_legacy_id);
        $orderCreated = $this->legacy->orders()->pluck('created_at', 'id');
        foreach ($events as $log) {
            $app = $appByLegacy[(int) $log->id] ?? null;
            $t = LegacyOrderStates::transition((string) $log->before_state_id, (string) $log->after_state_id);
            $isCreate = $log->action_id === 'create';
            $expectedFrom = $t === null ? null : $t[0]?->value;
            $expectedTo = $t === null ? null : $t[1]->value;
            $expectedAt = $isCreate ? $orderCreated[(int) $log->order_id] : $log->datetime;
            $ok = $app !== null
                && (int) $app->order_legacy_id === (int) $log->order_id
                && $app->type === $log->action_id
                && $app->actor_id === null
                && ($app->legacy_actor_id === null ? ! $log->is_staff : ($log->is_staff && (int) $app->legacy_actor_id === (int) $log->contact_id))
                && $app->from_status === $expectedFrom
                && $app->to_status === $expectedTo
                && (string) $app->occurred_at === (string) $expectedAt;
            if ($ok && ! $isCreate) {
                $hasText = $log->text !== null && $log->text !== '';
                if ($hasText) {
                    $textRows++;
                    $ok = DB::table('order_events')->where('legacy_id', (int) $log->id)->whereRaw('note LIKE BINARY ?', [$this->escapeLike($log->text)])->exists();
                } else {
                    $ok = $app->note === null;
                }
            }
            if (! $ok) {
                $mismatched[] = (int) $log->id;
            }
        }
        $report->check('подій: порядок, тип, актор, перехід, час і примітка (побайтово) збігаються', $events->count(), $events->count() - count($mismatched));
        $report->info("  приміток із текстом: {$textRows}");
        $report->check('приміток із текстом (легасі: text непорожній)', $e['text_rows'], $ours()->where('type', '<>', 'create')->whereNotNull('note')->count());
        $report->check('сума довжин приміток (не create)', $e['text_length'], (int) $ours()->where('type', '<>', 'create')->sum(DB::raw('CHAR_LENGTH(note)')));
        if ($mismatched !== []) {
            $report->info('  розбіжність, shop_order_log.id: '.implode(', ', $mismatched));
        }
    }

    /** How many legacy event rows have no event with that `legacy_id` in the app. */
    private function missingEvents($events): int
    {
        $ids = $events->pluck('id')->map(fn ($id) => (int) $id)->all();
        $present = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $present += DB::table('order_events')->whereIn('legacy_id', $chunk)->count();
        }

        return count($ids) - $present;
    }

    /**
     * P-167. Own rows (ADR 0029: `legacy_id IS NULL` means "ours") are not
     * what legacy is asked about: an expectation read from legacy cannot
     * contain them, so counting them on the app side turns every check red
     * the day the owner creates an order. Only the app side is narrowed;
     * expectations stay legacy's own (P-47). Items and events are scoped
     * through their ORDER, not through their own `legacy_id`: a row without
     * `legacy_id` inside a migrated order stays visible (the importer
     * always sets it), while a whole own order drops out.
     *
     * P-222: events are narrowed one step further, by their OWN `legacy_id`:
     * a manager's note on a migrated order (LeaveOrderNote) is ours, legacy's
     * journal cannot contain it, so it is in neither a count nor a mismatch.
     * An event of the importer that lost its `legacy_id` leaves this set, and
     * is caught by the count of events, by `missingEvents()` and by the check
     * of events without `legacy_id` and without an author.
     */
    private function migratedOrders(): \Illuminate\Database\Query\Builder
    {
        return DB::table('orders')->whereNotNull('orders.legacy_id');
    }

    private function migratedOrderIds(): \Closure
    {
        return fn ($q) => $q->select('mo.id')->from('orders as mo')->whereNotNull('mo.legacy_id');
    }

    private function migratedItems(): \Illuminate\Database\Query\Builder
    {
        return DB::table('order_items')->whereIn('order_items.order_id', $this->migratedOrderIds());
    }

    private function migratedEvents(): \Illuminate\Database\Query\Builder
    {
        return $this->migratedOrderEventsAnyOrigin()->whereNotNull('order_events.legacy_id');
    }

    /** Every event of a migrated order, ours included: only for the check that looks for the importer's lost `legacy_id`. */
    private function migratedOrderEventsAnyOrigin(): \Illuminate\Database\Query\Builder
    {
        return DB::table('order_events')->whereIn('order_events.order_id', $this->migratedOrderIds());
    }

    private function sum(string $table, string $column): string
    {
        $value = DB::table($table)
            ->when($table === 'rental_bookings', fn ($q) => $q->whereNotNull('legacy_id'))
            ->when($table === 'orders', fn ($q) => $q->whereNotNull('legacy_id'))
            ->when($table === 'order_items', fn ($q) => $q->whereIn('order_id', $this->migratedOrderIds()))
            ->selectRaw("CAST(COALESCE(SUM({$column}), 0) AS CHAR) as s")
            ->value('s');

        return bcadd((string) $value, '0', 4);
    }

    /** Count of app bookings that legacy says are V1 and that are null in the app. */
    private function v1InApp($items): int
    {
        $v1Ids = $items->filter(fn ($i) => $i->is_v1)->pluck('rental_id')->map(fn ($id) => (int) $id)->all();
        $n = 0;
        foreach (array_chunk($v1Ids, 500) as $chunk) {
            $n += DB::table('rental_bookings')->whereIn('legacy_id', $chunk)->whereNull('deposit_amount')->count();
        }

        return $n;
    }

    private function wrongCustomer($orders, $links): int
    {
        $appCustomer = DB::table('orders')->whereNotNull('legacy_id')->pluck('customer_id', 'legacy_id');
        $wrong = 0;
        foreach ($orders as $o) {
            $expected = $links[(int) $o->contact_id] ?? null;
            if ($expected === null || ($appCustomer[(int) $o->id] ?? null) === null || (int) $appCustomer[(int) $o->id] !== (int) $expected) {
                $wrong++;
            }
        }

        return $wrong;
    }

    private function checkOrders(ReconciliationReport $report, $orders): void
    {
        $mismatched = [];
        $comments = 0;
        $legacyLength = 0;
        foreach ($orders as $o) {
            $legacyLength += $o->comment === null ? 0 : mb_strlen($o->comment);
            $q = DB::table('orders')->where('legacy_id', (int) $o->id)->where('site', 'prokat')
                ->where('total_amount', $o->total)->where('discount_amount', $o->discount)->where('shipping_amount', $o->shipping)
                ->where('currency', $o->currency)
                ->whereRaw('created_at <=> ?', [$o->created_at]);
            if ($o->comment === null) {
                $q->whereNull('comment');
            } else {
                $comments++;
                $q->whereRaw('comment LIKE BINARY ?', [$this->escapeLike($o->comment)]);
            }
            if (! $q->exists()) {
                $mismatched[] = (int) $o->id;
            }
            $eventOk = DB::table('order_events as e')->join('orders as r', 'r.id', '=', 'e.order_id')
                ->where('r.legacy_id', (int) $o->id)->where('e.type', OrderEventType::Create->value)->whereNull('e.actor_id')->whereRaw('e.occurred_at <=> ?', [$o->created_at])->exists();
            if (! $eventOk) {
                $mismatched[] = (int) $o->id;
            }
        }
        $mismatched = array_values(array_unique($mismatched));

        $report->check('замовлень: суми, валюта, дата створення, коментар (побайтово) і дата події збігаються', count($orders), count($orders) - count($mismatched));
        $report->check('сума довжин коментарів', $legacyLength, (int) $this->migratedOrders()->sum(DB::raw('CHAR_LENGTH(comment)')));
        $report->info("  коментарів із текстом: {$comments}");
        if ($mismatched !== []) {
            $report->info('  розбіжність, legacy_id замовлень: '.implode(', ', $mismatched));
        }
    }

    /**
     * P-273. Expectations come from `deliveryAggregates()` (its own SQL over
     * legacy) and from the legacy rows through the explicit map; the app side
     * is read from `orders` of ETL rows only. Method, city and street are
     * compared per order, text with `LIKE BINARY`. Spellings are grouped by
     * their bytes on the legacy side. Prints counts and legacy ids, no value.
     */
    private function checkDelivery(ReconciliationReport $report): void
    {
        $report->info('-- Доставка (P-273) --');
        $g = $this->legacy->deliveryAggregates();
        $rows = $this->legacy->deliveries();

        $expected = [];
        $unknown = 0;
        foreach ($g['by_name'] as $name => $n) {
            $method = LegacyDeliveryMethod::fromShippingName((string) $name);
            if ($method === null) {
                $unknown += $n;

                continue;
            }
            $expected[$method->value] = ($expected[$method->value] ?? 0) + $n;
        }
        $report->check('замовлень зі способом доставки поза переліком відповідностей', 0, $unknown);
        foreach (DeliveryMethod::cases() as $case) {
            $report->check(
                'delivery_method = '.$case->value,
                $expected[$case->value] ?? 0,
                $this->migratedOrders()->where('delivery_method', $case->value)->count(),
            );
        }
        $report->check('замовлень без способу доставки (легасі: без рядка shipping_name)', (int) $this->legacy->aggregates()['orders'] - $g['method_rows'], $this->migratedOrders()->whereNull('delivery_method')->count());
        $report->check('delivery_city непорожніх (легасі: непорожніх shipping_address.city)', $g['city_filled'], $this->migratedOrders()->whereNotNull('delivery_city')->count());
        $report->check('delivery_address непорожніх (легасі: непорожніх shipping_address.street)', $g['street_filled'], $this->migratedOrders()->whereNotNull('delivery_address')->count());
        $report->check('delivery_city = \'\' (порожній рядок замість null)', 0, $this->migratedOrders()->where('delivery_city', '')->count());
        $report->check('delivery_address = \'\' (порожній рядок замість null)', 0, $this->migratedOrders()->where('delivery_address', '')->count());
        $report->check('відділення (delivery_branch_*) на перенесених: ETL їх не пише', 0, $this->migratedOrders()->where(fn ($q) => $q->whereNotNull('delivery_branch_name')->orWhereNotNull('delivery_branch_address'))->count());

        $mismatched = [];
        foreach ($rows as $d) {
            $method = ($d->shipping_name === null) ? null : LegacyDeliveryMethod::fromShippingName($d->shipping_name);
            $q = DB::table('orders')->where('legacy_id', (int) $d->order_id)->whereRaw('delivery_method <=> ?', [$method?->value]);
            foreach (['delivery_city' => $d->city, 'delivery_address' => $d->street] as $column => $value) {
                if ($value === null || $value === '') {
                    $q->whereNull($column);
                } else {
                    $q->whereRaw("{$column} LIKE BINARY ?", [$this->escapeLike($value)]);
                }
            }
            if (! $q->exists()) {
                $mismatched[] = (int) $d->order_id;
            }
        }
        $report->check('замовлень: спосіб, місто й адреса збігаються з легасі (місто й адреса побайтово)', count($rows), count($rows) - count($mismatched));
        if ($mismatched !== []) {
            $report->info('  розбіжність, legacy_id замовлень: '.implode(', ', $mismatched));
        }

        $report->info(sprintf(
            '  у легасі рядків: спосіб %d, місто %d (непорожніх %d), вулиця %d (непорожніх %d); порожнє = невідомо, не "не возили"',
            $g['method_rows'], $g['city_rows'], $g['city_filled'], $g['street_rows'], $g['street_filled'],
        ));
        $report->info(sprintf('  поза імпортом навмисно: ключ shipping_address.vddlennya-5 на %d замовленнях (непорожній на %d), рішення за власником', $g['branch_rows'], $g['branch_filled']));
    }

    private function checkItems(ReconciliationReport $report, $items): void
    {
        $mismatched = [];
        $legacyLength = 0;
        foreach ($items as $i) {
            $legacyLength += mb_strlen($i->name);
            $ok = DB::table('order_items as oi')->join('orders as o', 'o.id', '=', 'oi.order_id')
                ->where('oi.legacy_id', (int) $i->item_id)->where('o.legacy_id', (int) $i->order_id)
                ->where('oi.unit_price', $i->price)->where('oi.quantity', $i->quantity)
                ->where('oi.kind', $i->rental_id === null ? 'sale' : 'rental')
                ->whereRaw('oi.name_snapshot LIKE BINARY ?', [$this->escapeLike($i->name)])
                ->when(
                    $this->isLinked($i),
                    fn ($q) => $q
                        ->whereExists(fn ($q) => $q->selectRaw('1')->from('catalogue_products as p')->whereColumn('p.id', 'oi.catalogue_product_id')->where('p.legacy_id', (int) $i->product_id))
                        ->whereExists(fn ($q) => $q->selectRaw('1')->from('catalogue_product_variants as v')->whereColumn('v.id', 'oi.catalogue_product_variant_id')->where('v.legacy_id', (int) $i->sku_id)),
                    fn ($q) => $q->whereNull('oi.catalogue_product_id')->whereNull('oi.catalogue_product_variant_id'),
                )
                ->exists();
            if ($ok && $i->rental_id !== null) {
                $ok = DB::table('rental_bookings as b')->join('order_items as oi', 'oi.rental_booking_id', '=', 'b.id')
                    ->where('oi.legacy_id', (int) $i->item_id)->where('b.legacy_id', (int) $i->rental_id)
                    ->when(
                        $this->isLinked($i),
                        fn ($q) => $q->whereExists(fn ($q) => $q->selectRaw('1')->from('catalogue_products as p')->whereColumn('p.id', 'b.catalogue_product_id')->where('p.legacy_id', (int) $i->product_id)),
                        fn ($q) => $q->whereNull('b.catalogue_product_id'),
                    )
                    ->where('b.quantity', (int) $i->rental_quantity)->where('b.unit_price', $i->rental_price)
                    ->whereRaw('b.date_from = ?', [$i->date_from])->whereRaw('b.date_to = ?', [$i->date_to])
                    ->where('b.billed_days', (int) $i->total_days)->where('b.is_weekend', (bool) $i->weekend)
                    ->whereRaw('b.created_at <=> ?', [$i->rental_created_at])
                    ->when(
                        $i->is_v1 || bccomp((string) $i->deposit_price, '0', 4) === 0,
                        fn ($q) => $q->whereNull('b.deposit_amount'),
                        fn ($q) => $q->where('b.deposit_amount', $i->deposit_price),
                    )
                    ->exists();
            }
            if (! $ok) {
                $mismatched[] = (int) $i->item_id;
            }
        }

        $report->check('позицій: назва (побайтово), ціна, кількість, вид, товар, варіант, бронювання (дати, дні, вихідні, застава)', count($items), count($items) - count($mismatched));
        $report->check('сума довжин назв позицій', $legacyLength, (int) $this->migratedItems()->sum(DB::raw('CHAR_LENGTH(name_snapshot)')));
        if ($mismatched !== []) {
            $report->info('  розбіжність, shop_order_items.id: '.implode(', ', $mismatched));
        }
    }

    /** @var array<int, int>|null our variant legacy sku => legacy product id of the product it belongs to */
    private ?array $variantProduct = null;

    /** @var array<int, true>|null */
    private ?array $productLegacy = null;

    /**
     * Would this legacy item find its product AND its variant, and the variant
     * under that very product, in OUR catalogue? Read from the catalogue
     * tables (not from `order_items`), so it is independent of what the
     * importer wrote.
     */
    private function isLinked(object $item): bool
    {
        if ($this->variantProduct === null) {
            // aliases: both tables have `legacy_id`, and PDO collapses same-named columns (CLAUDE.md)
            $this->variantProduct = DB::table('catalogue_product_variants as v')
                ->join('catalogue_products as p', 'p.id', '=', 'v.catalogue_product_id')
                ->whereNotNull('v.legacy_id')->whereNotNull('p.legacy_id')
                ->select('v.legacy_id as variant_legacy_id', 'p.legacy_id as product_legacy_id')->get()
                ->mapWithKeys(fn ($r) => [(int) $r->variant_legacy_id => (int) $r->product_legacy_id])->all();
            $this->productLegacy = DB::table('catalogue_products')->whereNotNull('legacy_id')->pluck('legacy_id')
                ->mapWithKeys(fn ($id) => [(int) $id => true])->all();
        }

        return isset($this->productLegacy[(int) $item->product_id])
            && ($this->variantProduct[(int) $item->sku_id] ?? null) === (int) $item->product_id;
    }

    /**
     * The count of items written with empty keys. The expectation is derived
     * from legacy rows and from OUR CATALOGUE tables (which `sku_id` we do not
     * have) and only then compared with `order_items`; it is never "how many
     * nulls did we write", which could not go red. A second, catalogue-free
     * witness comes from legacy alone: items whose `sku_id` is not even in
     * legacy's `shop_product_skus` can never be linked.
     */
    private function checkUnlinked(ReconciliationReport $report, $items): void
    {
        $unlinked = $items->reject(fn ($i) => $this->isLinked($i));
        $expectedAll = $unlinked->count();
        $expectedRental = $unlinked->filter(fn ($i) => $i->rental_id !== null)->count();
        $expectedOrders = $unlinked->pluck('order_id')->unique()->count();
        $expectedSum = $unlinked->reduce(fn ($c, $i) => bcadd($c, bcmul((string) $i->price, (string) $i->quantity, 4), 4), '0.0000');

        $emptyItems = fn () => $this->migratedItems()->where(fn ($q) => $q->whereNull('catalogue_product_id')->orWhereNull('catalogue_product_variant_id'));

        $report->check('позицій без відповідника в каталозі (з легасі: sku_id чи товару в нашому каталозі немає)', $expectedAll, $emptyItems()->count());
        $report->check('  з них орендних', $expectedRental, $emptyItems()->where('kind', 'rental')->count());
        $report->check('  з них продажу', $expectedAll - $expectedRental, $emptyItems()->where('kind', 'sale')->count());
        $report->check('  у скількох замовленнях', $expectedOrders, $emptyItems()->distinct()->count('order_id'));
        $report->check('  сума price × quantity таких позицій', $expectedSum, bcadd((string) $emptyItems()->selectRaw('CAST(COALESCE(SUM(total_price),0) AS CHAR) as s')->value('s'), '0', 4));
        $report->check(
            'бронювань без товару (за орендними позиціями без відповідника)',
            $expectedRental,
            DB::table('rental_bookings')->whereNotNull('legacy_id')->whereNull('catalogue_product_id')->count(),
        );
        $report->check(
            'позицій, де порожній лише один із двох ключів',
            0,
            $this->migratedItems()->where(fn ($q) => $q->whereNull('catalogue_product_id')->whereNotNull('catalogue_product_variant_id')
                ->orWhere(fn ($q) => $q->whereNotNull('catalogue_product_id')->whereNull('catalogue_product_variant_id')))->count(),
        );
        // Owner's call of 2026-10-02: a line whose name legacy never stored
        // has no trace at all — no key and no name. We cannot invent one, so
        // the expectation comes from legacy (how many lines it left nameless)
        // rather than from zero. Demanding zero here would keep the check red
        // on an immutable fact of 2020, and a check that is always red stops
        // being a signal (P-29). It still fails if we lose a name legacy had.
        $namelessInLegacy = $unlinked->filter(fn ($i) => trim((string) $i->name) === '');
        $report->check(
            'позицій без сліду взагалі: ні ключа, ні назви (легасі теж не зберегло назви)',
            $namelessInLegacy->count(),
            $emptyItems()->where(fn ($q) => $q->whereNull('name_snapshot')->orWhere('name_snapshot', ''))->count(),
        );
        if ($namelessInLegacy->isNotEmpty()) {
            $report->info('  їхні legacy_id позицій: '.$namelessInLegacy->pluck('item_id')->implode(', '));
        }

        $ownIds = $this->legacy->itemIdsWithoutLegacySku();
        $ownLinked = 0;
        foreach (array_chunk($ownIds, 500) as $chunk) {
            $ownLinked += DB::table('order_items')->whereIn('legacy_id', $chunk)->whereNotNull('catalogue_product_variant_id')->count();
        }
        $report->info('  із них sku_id немає навіть у shop_product_skus самого легасі: '.count($ownIds));
        $report->check('позицій, чий sku_id немає й у самому легасі, але ключ у нас не порожній', 0, $ownLinked);
        $report->info('  без відповідника в нашому каталозі, хоча sku_id є в легасі (каталог не добрав): '.$unlinked->reject(fn ($i) => in_array((int) $i->item_id, $ownIds, true))->count());
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
