<?php

namespace App\Modules\Orders\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\ClientLegacyLink;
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
        $report->check('замовлень (COUNT)', $a['orders'], DB::table('orders')->where('site', 'prokat')->count());
        $report->check('замовлень з орендними позиціями', $a['rental_orders'], DB::table('order_items')->where('kind', 'rental')->distinct()->count('order_id'));
        $report->check(
            'замовлень без орендних позицій (з легасі: перенесені − з орендою)',
            (int) $a['orders'] - (int) $a['rental_orders'],
            DB::table('orders')->where('site', 'prokat')->whereNotExists(
                fn ($q) => $q->selectRaw('1')->from('order_items as i')->whereColumn('i.order_id', 'orders.id')->where('i.kind', 'rental')
            )->count(),
        );
        $report->check('позицій замовлень (COUNT)', $a['items'], DB::table('order_items')->count());
        $report->check('  з них орендних', $a['rental_items'], DB::table('order_items')->where('kind', 'rental')->count());
        $report->check('  з них продажу', $a['sale_items'], DB::table('order_items')->where('kind', 'sale')->count());
        $report->check('бронювань (COUNT)', $a['rental_items'], DB::table('rental_bookings')->whereNotNull('legacy_id')->count());
        $report->check('орендних позицій без бронювання', 0, DB::table('order_items')->where('kind', 'rental')->whereNull('rental_booking_id')->count());
        $report->check('позицій продажу з бронюванням', 0, DB::table('order_items')->where('kind', 'sale')->whereNotNull('rental_booking_id')->count());
        $report->check(
            'бронювань, на які не посилається жодна позиція',
            0,
            DB::table('rental_bookings as b')->whereNotNull('b.legacy_id')->whereNotExists(
                fn ($q) => $q->selectRaw('1')->from('order_items as i')->whereColumn('i.rental_booking_id', 'b.id')
            )->count(),
        );
        $report->check('замовлень без позицій', 0, DB::table('orders')->whereNotExists(
            fn ($q) => $q->selectRaw('1')->from('order_items as i')->whereColumn('i.order_id', 'orders.id')
        )->count());

        $report->info('-- Відбір: deleted і refunded не перенесені --');
        $excludedIds = $this->legacy->excludedOrderIds();
        $report->check('виключених у легасі (deleted + refunded)', $a['excluded'], count($excludedIds));
        $present = 0;
        foreach (array_chunk($excludedIds, 500) as $chunk) {
            $present += DB::table('orders')->whereIn('legacy_id', $chunk)->count();
        }
        $report->check('виключених, що трапилися в застосунку', 0, $present);

        $report->info('-- Гроші --');
        $report->check('сума total_amount', $a['total'], $this->sum('orders', 'total_amount'));
        $report->check('сума discount_amount', $a['discount'], $this->sum('orders', 'discount_amount'));
        $report->check('замовлень зі знижкою', $a['discounted_orders'], DB::table('orders')->where('discount_amount', '<>', 0)->count());
        $report->check('сума shipping_amount', $a['shipping'], $this->sum('orders', 'shipping_amount'));
        $report->check('сума позицій (price × quantity)', $a['items_sum'], $this->sum('order_items', 'total_price'));
        $report->check('сума total_price бронювань (rental_price × quantity)', $a['bookings_sum'], $this->sum('rental_bookings', 'total_price'));
        $report->check('сума unit_price бронювань (rental_price)', $a['unit_sum'], $this->sum('rental_bookings', 'unit_price'));
        $report->check('валюта: замовлень не в UAH, якщо в легасі всі UAH', 0, DB::table('orders')->where('currency', '<>', 'UAH')->count());

        $report->info('-- Застава: невідома, а не нульова --');
        $report->check('бронювань із відомою заставою (число)', $a['deposit_known'], DB::table('rental_bookings')->whereNotNull('legacy_id')->whereNotNull('deposit_amount')->count());
        $report->check('бронювань із невідомою заставою (null)', $a['deposit_unknown'], DB::table('rental_bookings')->whereNotNull('legacy_id')->whereNull('deposit_amount')->count());
        $report->check('  з них рядки V1 (легасі)', $a['deposit_v1'], $this->v1InApp($items));
        $report->check('бронювань із заставою рівно 0 (легасі нуля не каже ніколи)', 0, DB::table('rental_bookings')->whereNotNull('legacy_id')->where('deposit_amount', 0)->count());
        $report->check('сума відомих застав', $a['deposit_known_sum'], $this->sum('rental_bookings', 'deposit_amount'));

        $report->info('-- Статус, знижка, події --');
        $report->check('замовлень не в статусі returned', 0, DB::table('orders')->where('status', '<>', OrderStatus::Returned->value)->count());
        $report->check('бронювань не в статусі returned', 0, DB::table('rental_bookings')->whereNotNull('legacy_id')->where('status', '<>', 'returned')->count());
        $report->check('замовлень із discount_reason (має бути порожнім)', 0, DB::table('orders')->whereNotNull('discount_reason')->count());
        $report->check('замовлень без події створення', 0, DB::table('orders')->whereNotExists(
            fn ($q) => $q->selectRaw('1')->from('order_events as e')->whereColumn('e.order_id', 'orders.id')->whereNull('e.actor_id')->whereNull('e.from_status')
        )->count());
        $report->check('подій з актором', 0, DB::table('order_events')->whereNotNull('actor_id')->count());
        $report->check('подій усього (одна на замовлення, проміжних немає)', $a['orders'], DB::table('order_events')->count());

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
        $report->check('різних клієнтів у замовленнях (з легасі через походження)', $expectedClients, DB::table('orders')->distinct()->count('customer_id'));
        $report->check('різних контактів у замовленнях (легасі COUNT DISTINCT)', $a['contacts'], $orders->pluck('contact_id')->unique()->count());
        $report->check(
            'замовлень, де клієнт не той, що за походженням контакта',
            0,
            $this->wrongCustomer($orders, $links),
        );
        $report->check(
            'замовлень, чий customer_id не існує в clients',
            0,
            DB::table('orders')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('clients')->whereColumn('clients.id', 'orders.customer_id'))->count(),
        );

        $report->info('-- Значення, позиція за позицією --');
        $this->checkOrders($report, $orders);
        $this->checkItems($report, $items);

        $report->info('-- Не рахується --');
        $report->info('  зайнятість (occupancies) і події бронювань для історії не створюються: транзиту й обслуговування в легасі немає');
        $report->info('  застава видачі (deposits, P-42) не створюється: для історії її немає');

        return $report;
    }

    private function sum(string $table, string $column): string
    {
        $value = DB::table($table)
            ->when($table === 'rental_bookings', fn ($q) => $q->whereNotNull('legacy_id'))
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
                ->where('r.legacy_id', (int) $o->id)->whereNull('e.actor_id')->whereRaw('e.occurred_at <=> ?', [$o->created_at])->exists();
            if (! $eventOk) {
                $mismatched[] = (int) $o->id;
            }
        }
        $mismatched = array_values(array_unique($mismatched));

        $report->check('замовлень: суми, валюта, дата створення, коментар (побайтово) і дата події збігаються', count($orders), count($orders) - count($mismatched));
        $report->check('сума довжин коментарів', $legacyLength, (int) DB::table('orders')->sum(DB::raw('CHAR_LENGTH(comment)')));
        $report->info("  коментарів із текстом: {$comments}");
        if ($mismatched !== []) {
            $report->info('  розбіжність, legacy_id замовлень: '.implode(', ', $mismatched));
        }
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
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('catalogue_products as p')->whereColumn('p.id', 'oi.catalogue_product_id')->where('p.legacy_id', (int) $i->product_id))
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('catalogue_product_variants as v')->whereColumn('v.id', 'oi.catalogue_product_variant_id')->where('v.legacy_id', (int) $i->sku_id))
                ->exists();
            if ($ok && $i->rental_id !== null) {
                $ok = DB::table('rental_bookings as b')->join('order_items as oi', 'oi.rental_booking_id', '=', 'b.id')
                    ->where('oi.legacy_id', (int) $i->item_id)->where('b.legacy_id', (int) $i->rental_id)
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
        $report->check('сума довжин назв позицій', $legacyLength, (int) DB::table('order_items')->sum(DB::raw('CHAR_LENGTH(name_snapshot)')));
        if ($mismatched !== []) {
            $report->info('  розбіжність, shop_order_items.id: '.implode(', ', $mismatched));
        }
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
