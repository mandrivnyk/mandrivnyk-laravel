<?php

namespace App\Modules\Rental\Availability;

use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\ShopTime;
use App\Support\LocalizedName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-105 (on top of P-102) / ADR 0010 / ADR 0011: the board as the manager's sheet reads. A column
 * is one physical unit, a row is one day, a month at a time. It answers "which thing is taken",
 * not only "how many of N". Only reads; nothing here refuses anything.
 *
 * Per model the board has one column per unit and one extra lane, "not assigned". ADR 0011 puts
 * a booking on the model and the unit at issue, and the owner has not yet decided whether a unit
 * is bound at booking time. So a booking with `quantity` q and k units issued under it draws a
 * strip in k unit columns and q - k in the lane. The board is true whichever answer comes.
 *
 * What takes a column, in this order of precedence on one day:
 *  - a booking the unit is issued under (cause `booking` in `occupancies`), drawn over the days of
 *    the booking, both ends inclusive; З on the first day, С on the last;
 *  - a state of the unit that is not `ready` (cleaning, recompleting, repair, written off). The
 *    state has no dates of its own, so it is painted from the day of the last event that brought
 *    the unit to it (else from today) to the end of the window. A written-off unit keeps its column,
 *    muted, so the neighbours do not shift mid-season.
 * Booking wins over state on the same day; the state is then shown in the tooltip.
 *
 * What counts as a booking: every booking with a model that is not cancelled, returned ones
 * included. The migrated bookings are all `returned` (measured 2026-10-04: 3 788 of 3 788), so
 * leaving them out would make the board empty; this is the reading `HistoricalPeak` takes.
 *
 * P-195: a unit on the road (`transit_out`, `transit_back`) takes its column from the day it left until somebody confirmed
 * it arrived, painted after the booking and before the state. Servicing is not drawn from `occupancies` for a tracked unit:
 * its state already is that fact, with the same start and the same end. A counted model has no servicing recorded at all.
 * What does not count: transfer (`OccupancyCause`); nothing writes it, there is one location.
 * The denominator is the model's units that are not written off; no unit rows at all means
 * `units === null`: unknown, never 0. A day with more taken than there are units is a fact for the
 * manager, not a data error: the lane cell is outlined and clicking it lists the bookings.
 *
 * P-109: tabs. The owner declares groups of categories (`board_groups`); the board shows one group at
 * a time, and "Все інше" last, derived: the products whose category no group names (also those with no
 * category). A category is in at most one group (UNIQUE), so the tabs divide the board. With no group
 * declared there are no tabs and the board shows everything, and says so. The category filter narrows
 * inside the tab. A group only selects what the board shows; it is read here and nowhere else.
 *
 * P-115: a declared category brings its whole subtree, at any depth, whatever `includes_subcategory_products`
 * says (that flag is the storefront's). A product belongs to the tab of the nearest declared ancestor of its
 * category, itself included: the nearest wins over a farther one, so a subcategory declared in another group
 * is that group's, not its parent's. There is one nearest ancestor, so a product is in exactly one tab. "Все інше"
 * is then the products whose category has no declared ancestor. A tab may gather categories of different
 * branches (the field is multiple); nothing more is needed for "Різне".
 *
 * P-111: the order of the tabs is `board_groups.sort` and the order of the models inside a tab is
 * `catalogue_products.board_sort`, both written by dragging, never typed. "Все інше" has no `sort`: it is
 * appended last here, so no drag can move it. A model nobody placed goes after the placed ones, by name.
 * The categories (bands) inside a tab keep the order of the category tree.
 *
 * P-118: a unit pinned to a booking before issue is an `occupancies` row with an empty `actual_from`. It holds
 * its column like an issued one, but its cells are `pinned` (dashed, marked П instead of З), so a set-aside
 * thing is not read as one that has left. The pin adds a column to a query that was there, not a query.
 *
 * Queries do not depend on the number of days, columns, models or groups: groups with their categories
 * (one query), categories, their names, units, unit events, the bookings of the window, the issued
 * units of those bookings and the roads of the window (one query, P-195), products and their names (9 in all).
 */
final class OccupancyGrid
{
    public const PALETTE = 6;

    /** The key of the derived last tab; declared groups are keyed by their id. */
    public const OTHER = 'other';

    /**
     * @param  list<int>  $categoryIds  buttons chosen on the board; each brings its subtree, several union together
     * @return array{
     *   dates: list<string>,
     *   has_units: bool,
     *   categories: array<int, array{name: string, depth: int}>,
     *   tabs: list<array{key: string, name: string, declared: bool}>,
     *   tab: string|null,
     *   groups: list<array{category_id: int|null, name: string, models: list<array<string, mixed>>}>
     * }
     */
    public function build(CarbonImmutable $month, array $categoryIds = [], bool $onlyBusy = false, ?string $tab = null): array
    {
        $from = $month->startOfMonth();
        $to = $from->endOfMonth()->startOfDay();
        $dates = [];
        for ($d = $from; $d <= $to; $d = $d->addDay()) {
            $dates[] = $d->toDateString();
        }
        $today = ShopTime::dateString();

        $categories = CatalogueCategory::query()->orderBy('sort')->orderBy('id')->get(['id', 'parent_id', 'sort']);
        [$tabs, $declared] = $this->tabs();
        $tabOf = self::nearestDeclared($categories, $declared);
        $tab = $tabs === [] ? null : (collect($tabs)->contains('key', (string) $tab) ? (string) $tab : $tabs[0]['key']);

        $categoryNames = $this->categoryNames($categories);
        $options = $this->categoryOptionsForTab($categories, $categoryNames, $tabOf, $tab);
        $wanted = $categoryIds === [] ? null : collect($categoryIds)->flatMap(fn (int $id) => $this->withDescendants($categories, $id))->unique()->values()->all();

        $units = FleetUnit::query()->orderBy('inventory_no')->orderBy('id')->get();
        $unitsByProduct = $units->groupBy('catalogue_product_id');
        $since = $this->stateSince($units);

        // P-177: the order number and the client's NAME ride on this one query (two left joins), so the hover card of a
        // cell costs no query of its own. The phone is deliberately not selected: a tooltip appears by itself.
        $bookings = RentalBooking::query()
            ->whereNotNull('rental_bookings.catalogue_product_id')
            ->where('rental_bookings.status', '!=', BookingStatus::Cancelled->value)
            ->whereDate('rental_bookings.date_from', '<=', $to->toDateString())
            ->whereDate('rental_bookings.date_to', '>=', $from->toDateString())
            ->leftJoin('orders', 'orders.id', '=', 'rental_bookings.order_id')
            ->leftJoin('clients', 'clients.id', '=', 'orders.customer_id')
            ->orderBy('rental_bookings.date_from')->orderBy('rental_bookings.id')
            ->get(['rental_bookings.id', 'rental_bookings.order_id', 'rental_bookings.catalogue_product_id', 'rental_bookings.quantity', 'rental_bookings.date_from', 'rental_bookings.date_to', 'rental_bookings.status', 'orders.number as order_number', 'clients.name as client_name']);

        // P-195: the same query also reads the roads of the window (transit out and back, started and not ended before it),
        // so the board learns of them without a query of its own. A road is keyed by its unit, a booking row by its booking.
        $transit = array_map(fn (OccupancyCause $c) => $c->value, OccupancyCause::transit());
        $rows = Occupancy::query()
            ->whereNotNull('fleet_unit_id')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('cause', OccupancyCause::Booking->value)->whereIn('booking_id', $bookings->pluck('id')->all()))
                ->orWhere(fn ($q) => $q->whereIn('cause', $transit)->whereNotNull('actual_from')
                    ->whereDate('actual_from', '<=', $to->toDateString())
                    ->where(fn ($q) => $q->whereNull('actual_to')->orWhereDate('actual_to', '>=', $from->toDateString()))))
            ->orderBy('actual_from')->orderBy('id')
            ->get(['cause', 'booking_id', 'fleet_unit_id', 'actual_from', 'actual_to']);
        $issued = $rows->filter(fn ($o) => $o->cause === OccupancyCause::Booking)->groupBy('booking_id');
        $away = $rows->filter(fn ($o) => $o->cause !== OccupancyCause::Booking)->groupBy('fleet_unit_id');

        $knownIds = $bookings->pluck('catalogue_product_id')->merge($units->pluck('catalogue_product_id'))->unique()->values();
        // P-107: a counted model with an entered capacity is on the board even without a booking in the month.
        $products = CatalogueProduct::query()->whereIn('id', $knownIds->all())->orWhereNotNull('fleet_capacity')
            ->get(['id', 'slug', 'short_name', 'board_sort', 'catalogue_category_id', 'tracks_units', 'fleet_capacity'])->keyBy('id');
        $productIds = $knownIds->merge($products->keys())->unique()->values();
        $productNames = CatalogueProductTranslation::query()->whereIn('catalogue_product_id', $productIds->all())->get(['catalogue_product_id', 'locale', 'name'])->groupBy('catalogue_product_id');

        $groups = [];
        foreach ($productIds as $id) {
            $product = $products[$id] ?? null;
            $catId = $product?->catalogue_category_id;
            if ($tab !== null && ($tabOf[$catId] ?? self::OTHER) !== $tab) {
                continue;
            }
            if ($wanted !== null && ! in_array($catId, $wanted, true)) {
                continue;
            }
            $model = $this->model(
                (int) $id,
                $this->productName($product, $productNames[$id] ?? collect(), (int) $id),
                $product,
                $unitsByProduct[$id] ?? collect(),
                $bookings->where('catalogue_product_id', $id)->values(),
                $issued,
                $away,
                $since,
                $dates,
                $today,
            );
            if ($onlyBusy && ! $model['busy']) {
                continue;
            }
            $groups[$catId ?? 0]['models'][] = $model;
        }

        $order = $categories->pluck('sort', 'id')->all();
        $result = [];
        foreach ($groups as $catId => $group) {
            // P-111: placed models first in the order a person gave, then the unplaced ones by name.
            usort($group['models'], fn (array $a, array $b) => [$a['board_sort'] ?? PHP_INT_MAX, mb_strtolower($a['name']), $a['product_id']] <=> [$b['board_sort'] ?? PHP_INT_MAX, mb_strtolower($b['name']), $b['product_id']]);
            $result[] = [
                'category_id' => $catId === 0 ? null : $catId,
                'name' => $catId === 0 ? __('Без категорії') : ($categoryNames[$catId] ?? "#{$catId}"),
                'sort' => $catId === 0 ? PHP_INT_MAX : (int) ($order[$catId] ?? 0),
                'models' => $group['models'],
            ];
        }
        usort($result, fn (array $a, array $b) => [$a['sort'], mb_strtolower($a['name'])] <=> [$b['sort'], mb_strtolower($b['name'])]);

        return ['dates' => $dates, 'has_units' => $units->isNotEmpty(), 'categories' => $options, 'tabs' => $tabs, 'tab' => $tab, 'groups' => $result];
    }

    /**
     * The declared groups in order and "Все інше" last, and which tab each declared category is in (the declared
     * ones only; the subtree is resolved by `nearestDeclared`). One query for all groups. Without a declared
     * group: no tabs.
     *
     * @return array{0: list<array{key: string, name: string, declared: bool}>, 1: array<int, string>}
     */
    private function tabs(): array
    {
        $rows = DB::table('board_groups as g')
            ->leftJoin('board_group_categories as l', 'l.board_group_id', '=', 'g.id')
            ->orderBy('g.sort')->orderBy('g.id')
            ->get(['g.id', 'g.name', 'l.catalogue_category_id']);
        if ($rows->isEmpty()) {
            return [[], []];
        }

        $tabs = [];
        $tabOf = [];
        foreach ($rows as $row) {
            $tabs[(string) $row->id] = ['key' => (string) $row->id, 'name' => $row->name, 'declared' => true];
            if ($row->catalogue_category_id !== null) {
                $tabOf[(int) $row->catalogue_category_id] = (string) $row->id;
            }
        }
        $tabs = array_values($tabs);
        $tabs[] = ['key' => self::OTHER, 'name' => __('Все інше'), 'declared' => false];

        return [$tabs, $tabOf];
    }

    /**
     * P-115: the tab (group key) of every category that has a declared ancestor, itself included, by the nearest
     * one. A category with none is absent: it belongs to "Все інше". No queries: the categories are already loaded.
     * Used by the board and by the order-of-models screen, so the two cannot disagree about a tab.
     *
     * @param  Collection<int, CatalogueCategory>  $categories
     * @param  array<int, string>  $declared  category id => group key, the declared rows only
     * @return array<int, string>
     */
    public static function nearestDeclared(Collection $categories, array $declared): array
    {
        $parent = $categories->mapWithKeys(fn ($c) => [(int) $c->id => $c->parent_id === null ? null : (int) $c->parent_id])->all();
        $out = [];
        foreach ($parent as $id => $_) {
            $walk = $id;
            $seen = [];
            while ($walk !== null && ! isset($seen[$walk])) {
                if (isset($declared[$walk])) {
                    $out[$id] = $declared[$walk];
                    break;
                }
                $seen[$walk] = true;
                $walk = $parent[$walk] ?? null;
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, FleetUnit>  $units
     * @param  Collection<int, RentalBooking>  $bookings
     * @param  Collection<int|string, Collection<int, Occupancy>>  $issued
     * @param  Collection<int|string, Collection<int, Occupancy>>  $away  roads (transit out/back) by unit id
     * @param  array<int, array{day: string, note: string}>  $since
     * @param  list<string>  $dates
     * @return array<string, mixed>
     */
    private function model(int $id, string $name, ?CatalogueProduct $product, Collection $units, Collection $bookings, Collection $issued, Collection $away, array $since, array $dates, string $today): array
    {
        // P-107: a tracked model draws one named column per unit; a counted one draws nameless seats,
        // as many as the capacity a person entered. Units of a counted model cannot exist (the model refuses them).
        $tracked = (bool) $product?->tracks_units;
        if (! $tracked) {
            $units = collect();
        }
        $capacity = $tracked ? null : ($product?->fleet_capacity === null ? null : (int) $product->fleet_capacity);
        $available = $tracked
            ? ($units->isEmpty() ? null : $units->where('status', '!=', FleetUnitStatus::WrittenOff)->count())
            : $capacity;

        // Which booking is in which unit's column, and how many of its units are still without a thing.
        // P-118: a row with an empty `actual_from` is a unit set aside, not issued; it holds the column too.
        $perUnit = [];
        $pinned = [];
        $lane = [];
        foreach ($bookings as $b) {
            $rows = $issued->get($b->id, collect());
            $held = $rows->pluck('fleet_unit_id')->unique()->values();
            foreach ($held as $unitId) {
                $perUnit[$unitId][] = $b;
                $pinned[$unitId][$b->id] = $rows->where('fleet_unit_id', $unitId)->every(fn ($o) => $o->actual_from === null);
            }
            $lane[$b->id] = max(0, (int) $b->quantity - $held->count());
        }

        $colour = [];
        foreach ($bookings->values() as $i => $b) {
            $colour[$b->id] = $i % self::PALETTE;
        }

        $busy = false;
        $columns = [];

        // Nameless seats of a counted model: a booking takes the lowest seats that are free on all its days,
        // the rest of its quantity goes to the lane. A seat is not a thing: nothing is issued under it.
        if (! $tracked && $capacity !== null) {
            $taken = [];
            foreach ($bookings as $b) {
                $span = array_values(array_filter($dates, fn (string $d) => $d >= $b->date_from->toDateString() && $d <= $b->date_to->toDateString()));
                $need = (int) $b->quantity;
                for ($seat = 0; $seat < $capacity && $need > 0; $seat++) {
                    if (array_filter($span, fn (string $d) => isset($taken[$seat][$d])) !== []) {
                        continue;
                    }
                    foreach ($span as $d) {
                        $taken[$seat][$d] = true;
                    }
                    $perUnit['seat'.$seat][] = $b;
                    $lane[$b->id]--;
                    $need--;
                }
            }
        }
        for ($seat = 0; $seat < ($tracked ? 0 : (int) $capacity); $seat++) {
            $cells = $this->paint($perUnit['seat'.$seat] ?? [], $dates, $colour);
            $busy = $busy || $cells !== [];
            $columns[] = [
                'named' => false, 'seat' => $seat + 1, 'unit_id' => null, 'inventory_no' => null,
                'status' => 'seat', 'muted' => false, 'reason' => __('Безіменне місце :n: річ не обліковується поштучно', ['n' => $seat + 1]), 'cells' => $cells,
            ];
        }

        foreach ($units as $unit) {
            $paintedFrom = $since[$unit->id]['day'] ?? $today;
            $state = $unit->status === FleetUnitStatus::Ready ? null : $unit->status;
            $cells = $this->paint($perUnit[$unit->id] ?? [], $dates, $colour, $pinned[$unit->id] ?? []);
            $this->paintRoads($cells, $away[$unit->id] ?? collect(), $unit->inventory_no, $dates);
            $reason = null;
            if ($state !== null) {
                $reason = $state->label().($unit->condition_note ? ': '.$unit->condition_note : '').($since[$unit->id]['note'] ?? '');
                foreach ($dates as $date) {
                    if ($date < $paintedFrom) {
                        continue;
                    }
                    if (isset($cells[$date])) {
                        $cells[$date]['title'] .= '; '.__('також').': '.$reason;
                    } else {
                        $cells[$date] = [
                            'kind' => 'state', 'state' => $state->value, 'word' => $state->short(),
                            'title' => $unit->inventory_no.': '.$reason.' ('.__('з').' '.$paintedFrom.')',
                        ];
                    }
                }
            }
            $busy = $busy || $cells !== [];
            $columns[] = [
                'named' => true, 'seat' => null,
                'unit_id' => (int) $unit->id,
                'inventory_no' => $unit->inventory_no,
                'status' => $unit->status->value,
                'muted' => $unit->status === FleetUnitStatus::WrittenOff,
                'reason' => $reason,
                'cells' => $cells,
            ];
        }

        $laneCells = [];
        foreach ($dates as $date) {
            $covering = $bookings->filter(fn (RentalBooking $b) => $b->date_from->toDateString() <= $date && $b->date_to->toDateString() >= $date);
            $count = (int) $covering->sum(fn (RentalBooking $b) => $lane[$b->id]);
            $load = (int) $covering->sum('quantity');
            $loose = $covering->filter(fn (RentalBooking $b) => $lane[$b->id] > 0);
            if ($count > 0) {
                $busy = true;
                $laneCells[$date] = [
                    'count' => $count,
                    'over' => $available !== null && $load > $available,
                    'verbal' => $loose->contains(fn (RentalBooking $b) => $b->status === BookingStatus::Verbal),
                    'colour' => $colour[$loose->first()->id],
                    'booking_ids' => $loose->pluck('id')->map(fn ($i) => (int) $i)->all(),
                ];
            }
        }

        return [
            'product_id' => $id,
            'name' => $name,
            // P-110: the working name a person entered, or null; the header shows it, else `name`.
            'short_name' => $product?->short_name,
            // P-111: the place a person gave the model among its tab's models, or null (after the placed, by name).
            'board_sort' => $product?->board_sort === null ? null : (int) $product->board_sort,
            'units' => $available,
            'mode' => $tracked ? 'tracked' : 'counted',
            'lane_label' => $tracked ? __('не призн.') : ($capacity === null ? __('невідомо') : __('понад')),
            'lane_title' => $tracked
                ? __('Бронювання, під які ще не видано жодної речі')
                : ($capacity === null ? __('Кількість моделі невідома: усі бронювання тут, бо місць немає') : __('Бронювання понад місткість моделі: безіменних місць на них не вистачило')),
            'columns' => $columns,
            'lane' => $laneCells,
            'busy' => $busy,
            // P-177: what the hover card says of each booking of the model; no phone (see build()).
            'booking_facts' => $bookings->mapWithKeys(fn (RentalBooking $b) => [(int) $b->id => [
                'order_id' => $b->order_id === null ? null : (int) $b->order_id,
                'order_number' => $b->order_number === null ? null : (int) $b->order_number,
                'client' => $b->client_name,
                'from' => $b->date_from->toDateString(),
                'to' => $b->date_to->toDateString(),
                'status' => $b->status->value,
                'quantity' => (int) $b->quantity,
            ]])->all(),
        ];
    }

    /**
     * The booking strips of one column. Neighbours in a column never share a colour.
     *
     * @param  iterable<int, RentalBooking>  $bookings
     * @param  list<string>  $dates
     * @param  array<int, int>  $colour
     * @param  array<int, bool>  $pinned  booking id => its row in this column is a pin (not issued)
     * @return array<string, array<string, mixed>>
     */
    private function paint(iterable $bookings, array $dates, array $colour, array $pinned = []): array
    {
        $cells = [];
        $previous = null;
        foreach ($bookings as $b) {
            $c = $colour[$b->id];
            if ($previous !== null && $previous === $c) {
                $c = ($c + 1) % self::PALETTE;
            }
            $previous = $c;
            $first = $b->date_from->toDateString();
            $last = $b->date_to->toDateString();
            foreach ($dates as $date) {
                if ($date < $first || $date > $last) {
                    continue;
                }
                $cells[$date] = [
                    'kind' => 'booking',
                    'booking_id' => (int) $b->id,
                    'status' => $b->status->value,
                    'verbal' => $b->status === BookingStatus::Verbal,
                    'colour' => $c,
                    'start' => $date === $first,
                    'end' => $date === $last,
                    'pinned' => $pinned[$b->id] ?? false,
                    'title' => (($pinned[$b->id] ?? false) ? __('Закріплено, ще не видано').': ' : '').__('Бронь #:id', ['id' => $b->id]).", {$b->status->value}, {$first} – {$last}",
                ];
            }
        }

        return $cells;
    }

    /**
     * P-195: a unit on the road (ADR 0012: unpaid occupancy). From the day it left to the day somebody confirmed it
     * arrived; while not confirmed it is painted to the end of the window, because no date says it is over. A booking
     * strip that already takes the day keeps the cell and the road is said in its tooltip, like a state is.
     *
     * @param  array<string, array<string, mixed>>  $cells
     * @param  Collection<int, Occupancy>  $roads
     * @param  list<string>  $dates
     */
    private function paintRoads(array &$cells, Collection $roads, string $inventoryNo, array $dates): void
    {
        foreach ($roads as $road) {
            $out = $road->cause === OccupancyCause::TransitOut;
            $first = $road->actual_from->toDateString();
            $last = $road->actual_to?->toDateString();
            $text = $inventoryNo.': '.($out ? __('відправлено клієнту Новою Поштою') : __('повертається від клієнта Новою Поштою')).' ('.__('з').' '.$first
                .($last === null ? ', '.__('прибуття не підтверджене').')' : ', '.__('прибуло').' '.$last.')');
            foreach ($dates as $date) {
                if ($date < $first || ($last !== null && $date > $last)) {
                    continue;
                }
                if (isset($cells[$date])) {
                    $cells[$date]['title'] .= '; '.__('також').': '.($out ? __('у дорозі до клієнта') : __('у дорозі від клієнта'));
                } else {
                    $cells[$date] = [
                        'kind' => 'transit', 'transit' => $road->cause->value, 'word' => $out ? __('ВІДПР') : __('НАЗАД'),
                        'title' => $text, 'open' => $last === null,
                    ];
                }
            }
        }
    }

    /**
     * The bookings that make up one cell of a model, with their orders.
     *
     * @return Collection<int, object>
     */
    public function bookingsOn(int $productId, CarbonImmutable $day): Collection
    {
        return RentalBooking::query()
            ->where('rental_bookings.catalogue_product_id', $productId)
            ->where('rental_bookings.status', '!=', BookingStatus::Cancelled->value)
            ->whereDate('rental_bookings.date_from', '<=', $day->toDateString())
            ->whereDate('rental_bookings.date_to', '>=', $day->toDateString())
            ->leftJoin('orders', 'orders.id', '=', 'rental_bookings.order_id')
            ->leftJoin('clients', 'clients.id', '=', 'orders.customer_id')
            ->orderBy('rental_bookings.date_from')
            ->orderBy('rental_bookings.id')
            // P-177: the panel is opened on purpose, so it may carry the phone; still ONE query for the order and the client.
            ->select(['rental_bookings.id', 'rental_bookings.order_id', 'rental_bookings.quantity', 'rental_bookings.date_from', 'rental_bookings.date_to', 'rental_bookings.status', 'orders.number as order_number', 'orders.status as order_status', 'orders.channel as order_channel', 'orders.total_amount as order_total', 'clients.id as client_id', 'clients.name as client_name', 'clients.phone as client_phone'])
            ->selectSub($this->assignedUnits(true), 'unit_names')
            ->selectSub($this->assignedUnits(false), 'pinned_names')
            ->get();
    }

    /**
     * The denominator of a model for the detail. Tracked: units that are not written off, null when none
     * are registered. Counted: the entered capacity, null while unknown (P-107).
     */
    public function unitsOf(int $productId): ?int
    {
        $product = CatalogueProduct::query()->find($productId, ['id', 'tracks_units', 'fleet_capacity']);
        if ($product === null || ! $product->tracks_units) {
            return $product?->fleet_capacity === null ? null : (int) $product->fleet_capacity;
        }

        $row = FleetUnit::query()->where('catalogue_product_id', $productId)
            ->selectRaw('count(*) as total, coalesce(sum(status != ?), 0) as available', [FleetUnitStatus::WrittenOff->value])->first();

        return (int) $row->total === 0 ? null : (int) $row->available;
    }

    /**
     * P-103 / P-118: the units issued under a booking (`$issued`), or pinned to it and not issued yet, as a JSON array of inventory numbers, in the same
     * query as the booking (a correlated subquery). A booking nobody issued gives NULL.
     */
    private function assignedUnits(bool $issued)
    {
        return Occupancy::query()
            ->when($issued, fn ($q) => $q->whereNotNull('occupancies.actual_from'), fn ($q) => $q->whereNull('occupancies.actual_from'))
            ->join('fleet_units', 'fleet_units.id', '=', 'occupancies.fleet_unit_id')
            ->whereColumn('occupancies.booking_id', 'rental_bookings.id')
            ->where('occupancies.cause', OccupancyCause::Booking->value)
            ->selectRaw('JSON_ARRAYAGG(fleet_units.inventory_no)');
    }

    /** @return list<string> */
    public static function unitNames(?string $json): array
    {
        return $json === null ? [] : array_values(array_map('strval', json_decode($json, true) ?: []));
    }

    /**
     * The day each non-ready unit got its current state: the last event that brought it there.
     * One query for all units. No such event (the state was set by hand) means "from today".
     *
     * @param  Collection<int, FleetUnit>  $units
     * @return array<int, array{day: string, note: string}>
     */
    private function stateSince(Collection $units): array
    {
        $notReady = $units->filter(fn (FleetUnit $u) => $u->status !== FleetUnitStatus::Ready);
        $events = FleetUnitEvent::query()->whereIn('fleet_unit_id', $notReady->pluck('id')->all())->orderBy('occurred_at')->orderBy('id')->get(['fleet_unit_id', 'to_status', 'occurred_at', 'note']);
        $since = [];
        foreach ($notReady as $unit) {
            $event = $events->where('fleet_unit_id', $unit->id)->filter(fn ($e) => $e->to_status === $unit->status)->last();
            if ($event !== null) {
                $since[$unit->id] = ['day' => $event->occurred_at->toDateString(), 'note' => $event->note ? ' ('.$event->note.')' : ''];
            }
        }

        return $since;
    }

    /**
     * @param  Collection<int, CatalogueCategory>  $categories
     * @return array<int, string>
     */
    private function categoryNames(Collection $categories): array
    {
        $names = CatalogueCategoryTranslation::query()->whereIn('catalogue_category_id', $categories->pluck('id')->all())->get(['catalogue_category_id', 'locale', 'name'])->groupBy('catalogue_category_id');
        $out = [];
        foreach ($categories as $c) {
            $t = $names[$c->id] ?? collect();
            $out[$c->id] = LocalizedName::of($t) ?? "#{$c->id}";
        }

        return $out;
    }

    /**
     * The category buttons of the open tab: only categories whose nearest declared ancestor is
     * this tab (P-115 — the same cut the board itself filters by), flattened in tree order with
     * their depth *within that cut*, not the absolute depth, so a tab whose declared category
     * sits deep in the tree still starts its own buttons at depth 0. With no tabs declared the
     * whole tree qualifies, same as before tabs existed.
     *
     * @param  Collection<int, CatalogueCategory>  $categories
     * @param  array<int, string>  $names
     * @param  array<int, string>  $tabOf  category id => tab key, every category that has one
     * @return array<int, array{name: string, depth: int}>
     */
    private function categoryOptionsForTab(Collection $categories, array $names, array $tabOf, ?string $tab): array
    {
        $children = $categories->groupBy(fn ($c) => $c->parent_id ?? 0);
        $inTab = fn (int $id): bool => $tab === null || (($tabOf[$id] ?? self::OTHER) === $tab);
        $out = [];
        $walk = function (int $parent, int $depth) use (&$walk, $children, $names, $inTab, &$out): void {
            foreach ($children[$parent] ?? [] as $c) {
                $id = (int) $c->id;
                if (isset($out[$id])) {
                    continue;
                }
                if ($inTab($id)) {
                    $out[$id] = ['name' => $names[$id], 'depth' => $depth];
                    $walk($id, $depth + 1);
                } else {
                    $walk($id, $depth);
                }
            }
        };
        $walk(0, 0);

        return $out;
    }

    /**
     * @param  Collection<int, CatalogueCategory>  $categories
     * @return list<int>
     */
    private function withDescendants(Collection $categories, int $id): array
    {
        $children = $categories->groupBy('parent_id');
        $ids = [$id];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($children[$ids[$i]] ?? [] as $c) {
                if (! in_array((int) $c->id, $ids, true)) {
                    $ids[] = (int) $c->id;
                }
            }
        }

        return $ids;
    }

    /** @param Collection<int, CatalogueProductTranslation> $translations */
    private function productName(?CatalogueProduct $product, Collection $translations, int $id): string
    {
        if ($product === null) {
            return "#{$id}";
        }

        return LocalizedName::of($translations) ?? $product->slug;
    }
}
