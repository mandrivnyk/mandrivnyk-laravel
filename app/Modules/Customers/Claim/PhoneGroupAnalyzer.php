<?php

namespace App\Modules\Customers\Claim;

use Illuminate\Support\Facades\DB;

/**
 * P-422, docs/tasks/P-422-one-number-belongs-to-several-people.md. Reads `clients`, `orders`
 * and `order_events` and divides the phone-key groups (a `phone_key` carried by more than one
 * `clients` row) into classes that say what the number alone may hand over to a claimant.
 *
 * READ ONLY: nothing here writes, and the command around it proves that with `CHECKSUM TABLE`
 * before and after. The output holds counts and `legacy_contact_id` pointers only; names,
 * emails and numbers are read to compare and never leave this class.
 *
 * Three causes are told apart, and the third is tested, not recalled:
 *  - `one_person`      one person recorded in several rows (same name, or the same name spelled
 *                      shorter, longer or with a typo);
 *  - `different_people` several people behind one number (names with nothing in common, or a
 *                      common part only: a household);
 *  - `admin`           the trace of an order entered by staff that stayed on the admin row.
 * There is no flag for staff in the data, so a row counts as staff when it holds at least
 * STAFF_ROW_MIN_ORDERS orders and at least STAFF_ROW_MIN_SHARE of them were entered by staff
 * (a `create` event with a legacy actor, or a channel other than `site`). In the whole
 * database 1668 of 1672 rows with orders hold exactly one order, so three is far outside.
 */
class PhoneGroupAnalyzer
{
    public const STAFF_ROW_MIN_ORDERS = 3;

    public const STAFF_ROW_MIN_SHARE = 0.5;

    /** A name pair counts as a typo when the keys differ by at most this many letters and are long enough. */
    private const TYPO_MAX_DISTANCE = 2;

    private const TYPO_MIN_LENGTH = 6;

    /** Two orders of one number this close, on rows of the same name, read as a double submit. */
    private const DOUBLE_SUBMIT_SECONDS = 3600;

    /**
     * @param  array<int, array{name: ?string, email: ?string, phone_key: ?string, source: string, legacy: ?int}>  $clients  keyed by clients.id
     * @param  list<array{id: int, number: int, client: int, at: int, staff: bool, city: bool, address: bool, items: bool, dates: bool}>  $orders
     */
    public function analyze(array $clients, array $orders): array
    {
        $byClient = [];
        foreach ($orders as $order) {
            $byClient[$order['client']][] = $order;
        }

        $rowsByKey = [];
        foreach ($clients as $id => $client) {
            if ($client['phone_key'] !== null) {
                $rowsByKey[$client['phone_key']][] = $id;
            }
        }
        ksort($rowsByKey);
        $shared = array_filter($rowsByKey, fn (array $ids): bool => count($ids) > 1);

        $staffRows = $this->staffRows($clients, $byClient);

        $groups = [];
        $groupOf = [];
        foreach ($shared as $key => $ids) {
            $group = $this->group($ids, $clients, $byClient, $staffRows);
            $groups[] = $group;
            foreach ($ids as $id) {
                $groupOf[$id] = $key;
            }
        }

        return [
            'groups' => $groups,
            'staff_rows' => $staffRows,
            'tests' => $this->traceTests($groups, $clients, $orders, $byClient, $groupOf, $shared),
            'orders' => $this->orderSplit($groups, $clients, $orders, $byClient, $staffRows, $groupOf),
            'facts' => $this->claimantFacts($orders, $groupOf, $clients),
            'totals' => [
                'clients' => count($clients),
                'orders' => count($orders),
                'groups' => count($groups),
                'group_clients' => array_sum(array_map(fn (array $g): int => $g['rows'], $groups)),
                'group_orders' => array_sum(array_map(fn (array $g): int => $g['orders'], $groups)),
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> keyed by clients.id */
    private function staffRows(array $clients, array $byClient): array
    {
        $found = [];
        foreach ($byClient as $clientId => $own) {
            $n = count($own);
            if ($n < self::STAFF_ROW_MIN_ORDERS) {
                continue;
            }
            $entered = count(array_filter($own, fn (array $o): bool => $o['staff']));
            if ($entered / $n < self::STAFF_ROW_MIN_SHARE) {
                continue;
            }
            $times = array_column($own, 'at');
            $found[$clientId] = [
                'orders' => $n,
                'entered_by_staff' => $entered,
                'span_days' => (int) floor((max($times) - min($times)) / 86400),
                'within_one_minute' => max($times) - min($times) < 60,
                'legacy' => $clients[$clientId]['legacy'] !== null,
                'anchor' => $clients[$clientId]['legacy'],
                'in_shared_group' => $clients[$clientId]['phone_key'] !== null
                    && count(array_filter($clients, fn (array $c): bool => $c['phone_key'] === $clients[$clientId]['phone_key'])) > 1,
                'with_address' => count(array_filter($own, fn (array $o): bool => $o['address'])),
            ];
        }

        return $found;
    }

    private function group(array $ids, array $clients, array $byClient, array $staffRows): array
    {
        $holders = array_values(array_filter($ids, fn (int $id): bool => ! empty($byClient[$id])));
        $orders = array_merge(...array_map(fn (int $id): array => $byClient[$id] ?? [], $ids));
        $staffInGroup = array_values(array_filter($ids, fn (int $id): bool => isset($staffRows[$id])));

        $relationRows = $holders ?: $ids;
        [$relation, $viaTypo] = $this->relation(array_map(fn (int $id): ?string => $clients[$id]['name'], $relationRows));
        $exactNames = count(array_unique(array_map(fn (int $id): string => mb_strtolower(trim((string) $clients[$id]['name'])), $relationRows))) === 1;

        $class = match (true) {
            $staffInGroup !== [] => PhoneGroupClass::StaffNumber,
            $holders === [] => PhoneGroupClass::NoHistory,
            count($holders) === 1 => PhoneGroupClass::OneHolder,
            $relation === 'same' => PhoneGroupClass::SamePerson,
            $relation === 'variant' => PhoneGroupClass::SamePersonVariant,
            $relation === 'overlap' => PhoneGroupClass::Household,
            default => PhoneGroupClass::DifferentPeople,
        };

        $cause = match (true) {
            $staffInGroup !== [] => 'admin',
            in_array($relation, ['same', 'variant'], true) => 'one_person',
            default => 'different_people',
        };

        $times = array_column($orders, 'at');
        $emails = array_unique(array_filter(array_map(
            fn (int $id): ?string => $clients[$id]['email'] ? mb_strtolower(trim($clients[$id]['email'])) : null,
            $holders,
        )));

        return [
            'class' => $class,
            'cause' => $cause,
            'relation' => $relation,
            'via_typo' => $viaTypo,
            'exact_names' => $exactNames,
            'rows' => count($ids),
            'holders' => count($holders),
            'orders' => count($orders),
            'anchor' => min(array_filter(array_map(fn (int $id): ?int => $clients[$id]['legacy'], $ids)) ?: [0]) ?: null,
            'sources' => count(array_unique(array_map(fn (int $id): string => $clients[$id]['source'], $ids))),
            'shop_rows' => count(array_filter($ids, fn (int $id): bool => $clients[$id]['source'] === 'shop')),
            'names' => count(array_unique(array_map(fn (int $id): string => $this->key($clients[$id]['name']), $holders))),
            'staff_entered' => count(array_filter($orders, fn (array $o): bool => $o['staff'])),
            'span_days' => $times ? (int) floor((max($times) - min($times)) / 86400) : 0,
            'email_conflict' => count($emails) > 1,
            'one_email' => count($emails) === 1 && count(array_filter($holders, fn (int $id): bool => (bool) $clients[$id]['email'])) > 1,
            'double_submit' => $this->doubleSubmit($holders, $clients, $byClient),
            'same_day_holders' => $this->sameDayHolders($holders, $byClient),
            'unnamed_holders' => count(array_filter($relationRows, fn (int $id): bool => $this->key($clients[$id]['name']) === '')),
            'staff_row' => $staffInGroup !== [],
        ];
    }

    private function key(?string $name): string
    {
        $tokens = $this->tokens($name);

        return implode(' ', $tokens);
    }

    /** @return list<string> */
    private function tokens(?string $name): array
    {
        $name = mb_strtolower($name ?? '');
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name);
        $tokens = array_values(array_filter(explode(' ', trim($name)), fn (string $t): bool => $t !== ''));
        sort($tokens);

        return $tokens;
    }

    /**
     * The weakest relation between any two distinct names: same | variant | overlap | none.
     * `variant` covers one name being the other with something added, and a typo. An empty
     * name is related to nothing. Returns [relation, whether a typo was needed to reach it].
     */
    private function relation(array $names): array
    {
        $keys = array_values(array_unique(array_map(fn (?string $n): string => $this->key($n), $names)));
        if (count($keys) === 1 && $keys[0] !== '') {
            return ['same', false];
        }

        $worst = 'same';
        $viaTypo = false;
        $rank = ['same' => 0, 'variant' => 1, 'overlap' => 2, 'none' => 3];
        foreach ($keys as $i => $a) {
            foreach ($keys as $j => $b) {
                if ($j <= $i) {
                    continue;
                }
                $rel = $this->pair($a, $b);
                if ($rel === 'typo') {
                    $viaTypo = true;
                    $rel = 'variant';
                }
                if ($rank[$rel] > $rank[$worst]) {
                    $worst = $rel;
                }
            }
        }

        return [$worst, $viaTypo && $worst === 'variant'];
    }

    private function pair(string $a, string $b): string
    {
        if ($a === '' || $b === '') {
            return 'none';
        }
        if ($a === $b) {
            return 'same';
        }
        $ta = explode(' ', $a);
        $tb = explode(' ', $b);
        $common = array_intersect($ta, $tb);
        if ($common !== [] && (count($common) === count($ta) || count($common) === count($tb))) {
            return 'variant';
        }
        if (min(mb_strlen($a), mb_strlen($b)) >= self::TYPO_MIN_LENGTH && $this->distance($a, $b) <= self::TYPO_MAX_DISTANCE) {
            return 'typo';
        }

        return $common !== [] ? 'overlap' : 'none';
    }

    /** Levenshtein on letters, not bytes: PHP's own counts a Cyrillic letter as two. */
    private function distance(string $a, string $b): int
    {
        $map = [];
        $encode = function (string $s) use (&$map): string {
            $out = '';
            foreach (mb_str_split(mb_substr($s, 0, 100)) as $ch) {
                $map[$ch] ??= chr(1 + count($map) % 250);
                $out .= $map[$ch];
            }

            return $out;
        };

        return levenshtein($encode($a), $encode($b));
    }

    private function doubleSubmit(array $holders, array $clients, array $byClient): bool
    {
        foreach ($holders as $i => $a) {
            foreach ($holders as $j => $b) {
                if ($j <= $i || $this->key($clients[$a]['name']) !== $this->key($clients[$b]['name'])) {
                    continue;
                }
                foreach ($byClient[$a] as $oa) {
                    foreach ($byClient[$b] as $ob) {
                        if (abs($oa['at'] - $ob['at']) <= self::DOUBLE_SUBMIT_SECONDS) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /** The most rows of the group that have an order dated the same calendar day. */
    private function sameDayHolders(array $holders, array $byClient): int
    {
        $days = [];
        foreach ($holders as $id) {
            foreach (array_unique(array_map(fn (array $o): string => date('Y-m-d', $o['at']), $byClient[$id])) as $day) {
                $days[$day] = ($days[$day] ?? 0) + 1;
            }
        }

        return $days ? max($days) : 0;
    }

    /** The checks that look for the admin trace, each over the shared groups, counted as groups. */
    private function traceTests(array $groups, array $clients, array $orders, array $byClient, array $groupOf, array $shared): array
    {
        // 1) A row with several orders mostly entered by staff (the admin row itself).
        $staffRowGroups = count(array_filter($groups, fn (array $g): bool => $g['staff_row']));

        // 2) Orders entered by staff on an ordinary one-order row: the manager typed it for the
        //    client and the contact kept. This is the opposite of the admin trace.
        $enteredGroups = count(array_filter($groups, fn (array $g): bool => $g['staff_entered'] > 0));
        $enteredOrders = array_sum(array_map(fn (array $g): int => $g['staff_row'] ? 0 : $g['staff_entered'], $groups));

        // 3) The name of the previous client: an order in a shared group whose row has the same
        //    name as a row of another number with an order within 24 hours.
        $byName = [];
        foreach ($orders as $o) {
            $byName[$this->key($clients[$o['client']]['name'])][] = $o;
        }
        $echo = 0;
        $echoGroups = [];
        foreach ($orders as $o) {
            $row = $clients[$o['client']];
            if ($row['phone_key'] === null || ! isset($groupOf[$o['client']])) {
                continue;
            }
            $key = $this->key($row['name']);
            if ($key === '') {
                continue;
            }
            foreach ($byName[$key] as $other) {
                if ($other['client'] !== $o['client']
                    && $clients[$other['client']]['phone_key'] !== $row['phone_key']
                    && abs($other['at'] - $o['at']) <= 86400) {
                    $echo++;
                    $echoGroups[$groupOf[$o['client']]] = true;
                    break;
                }
            }
        }

        // 4) Longest run of consecutive orders (by time, then number) on one row, over the whole shop.
        $sorted = $orders;
        usort($sorted, fn (array $a, array $b): int => [$a['at'], $a['number']] <=> [$b['at'], $b['number']]);
        $longest = 0;
        $runs3 = 0;
        $run = 0;
        $prev = null;
        foreach ($sorted as $o) {
            $run = $prev === $o['client'] ? $run + 1 : 1;
            $prev = $o['client'];
            $longest = max($longest, $run);
            if ($run === 3) {
                $runs3++;
            }
        }

        // 5) Rows just under the staff-row threshold: two orders, at least one entered by staff.
        $twoOrderRows = array_filter($byClient, fn (array $own): bool => count($own) === self::STAFF_ROW_MIN_ORDERS - 1);
        $twoWithStaff = array_filter($twoOrderRows, fn (array $own): bool => count(array_filter($own, fn (array $o): bool => $o['staff'])) > 0);

        return [
            'two_order_rows' => count($twoOrderRows),
            'two_order_rows_with_staff' => count($twoWithStaff),
            'staff_row_groups' => $staffRowGroups,
            'staff_entered_groups' => $enteredGroups,
            'staff_entered_orders_off_admin_row' => $enteredOrders,
            'echo_orders' => $echo,
            'echo_groups' => count($echoGroups),
            'longest_run' => $longest,
            'runs_of_three_or_more' => $runs3,
            'burst_groups' => count(array_filter($groups, fn (array $g): bool => $g['same_day_holders'] >= 3)),
        ];
    }

    private function orderSplit(array $groups, array $clients, array $orders, array $byClient, array $staffRows, array $groupOf): array
    {
        $noKey = 0;
        $solo = 0;
        foreach ($orders as $o) {
            $c = $clients[$o['client']];
            if ($c['phone_key'] === null) {
                $noKey++;
            } elseif (! isset($groupOf[$o['client']])) {
                $solo++;
            }
        }

        $returnToNobody = 0;
        $ownStaffLike = 0;
        foreach ($staffRows as $id => $row) {
            if ($row['legacy']) {
                $returnToNobody += $row['orders'];
            } else {
                $ownStaffLike += $row['orders'];
            }
        }

        $byDisposition = ['all' => 0, 'second' => 0, 'manager' => 0, 'nothing' => 0];
        foreach ($groups as $g) {
            $byDisposition[$g['class']->disposition()] += $g['orders'];
        }

        return [
            'solo_number' => $solo,
            'no_usable_number' => $noKey,
            'by_disposition' => $byDisposition,
            'on_legacy_staff_rows' => $returnToNobody,
            'on_own_staff_like_rows' => $ownStaffLike,
        ];
    }

    /** What the order itself holds that a claimant could be asked to name. */
    private function claimantFacts(array $orders, array $groupOf, array $clients): array
    {
        $in = array_values(array_filter($orders, fn (array $o): bool => isset($groupOf[$o['client']])));

        return [
            'orders' => count($in),
            'with_items' => count(array_filter($in, fn (array $o): bool => $o['items'])),
            'with_dates' => count(array_filter($in, fn (array $o): bool => $o['dates'])),
            'with_city' => count(array_filter($in, fn (array $o): bool => $o['city'])),
            'with_address' => count(array_filter($in, fn (array $o): bool => $o['address'])),
            'with_row_email' => count(array_filter($in, fn (array $o): bool => (bool) $clients[$o['client']]['email'])),
        ];
    }

    /**
     * The relation between two names by the SAME yardstick that told the classes apart: same | variant | overlap | none.
     * A typo counts as `variant`, as it does inside a group. P-426 asks it of the name the claimant gave against the
     * name on a client row, so the "second" question is measured exactly as the class was.
     */
    public function nameRelation(?string $a, ?string $b): string
    {
        $rel = $this->pair($this->key($a), $this->key($b));

        return $rel === 'typo' ? 'variant' : $rel;
    }

    /**
     * Loads the rows with plain queries; used by the command. With a `$phoneKey` (P-426) only the rows of that one
     * number and their orders are read: the analysis of one number is the same as it is inside the whole database,
     * because a row is judged by its own orders and the group is made of the rows that share the key.
     */
    public function load(?string $phoneKey = null): array
    {
        $ids = $phoneKey === null ? null : DB::table('clients')->where('phone_key', $phoneKey)->pluck('id')->all();

        $links = DB::table('client_legacy_links')
            ->when($ids !== null, fn ($q) => $q->whereIn('client_id', $ids))
            ->select('client_id', DB::raw('MIN(legacy_contact_id) as anchor'))
            ->groupBy('client_id')->pluck('anchor', 'client_id');

        $clients = [];
        foreach (DB::table('clients')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->select('id', 'name', 'email', 'phone_key', 'source_site')->orderBy('id')->get() as $c) {
            $clients[(int) $c->id] = [
                'name' => $c->name, 'email' => $c->email, 'phone_key' => $c->phone_key,
                'source' => (string) $c->source_site, 'legacy' => isset($links[$c->id]) ? (int) $links[$c->id] : null,
            ];
        }

        $rows = DB::table('orders as o')
            ->leftJoin('order_events as e', fn ($j) => $j->on('e.order_id', '=', 'o.id')->where('e.type', 'create'))
            ->when($ids !== null, fn ($q) => $q->whereIn('o.customer_id', $ids))
            ->select('o.id', 'o.number', 'o.customer_id', 'o.created_at', 'o.channel', 'o.delivery_city', 'o.delivery_address', 'e.legacy_actor_id')
            ->orderBy('o.id')->get();
        $orderIds = $ids === null ? null : $rows->pluck('id')->all();

        $withItems = DB::table('order_items')->when($orderIds !== null, fn ($q) => $q->whereIn('order_id', $orderIds))->distinct()->pluck('order_id')->flip();
        $withDates = DB::table('rental_bookings')->when($orderIds !== null, fn ($q) => $q->whereIn('order_id', $orderIds))->whereNotNull('date_from')->distinct()->pluck('order_id')->flip();

        $orders = [];
        foreach ($rows as $o) {
            $orders[] = [
                'id' => (int) $o->id, 'number' => (int) $o->number, 'client' => (int) $o->customer_id,
                'at' => strtotime((string) $o->created_at),
                'staff' => $o->legacy_actor_id !== null || ($o->channel !== null && $o->channel !== 'site'),
                'city' => (string) $o->delivery_city !== '', 'address' => (string) $o->delivery_address !== '',
                'items' => isset($withItems[$o->id]), 'dates' => isset($withDates[$o->id]),
            ];
        }

        return [$clients, $orders];
    }
}
