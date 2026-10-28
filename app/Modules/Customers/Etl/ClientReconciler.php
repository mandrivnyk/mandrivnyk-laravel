<?php

namespace App\Modules\Customers\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Rental\Etl\ReconciliationReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * `customers:clients:verify` — P-55, docs/tasks/P-55-clients-etl.md,
 * "Звірка". Every expectation is built from legacy, not from what the
 * importer wrote: the per-site COUNTs come from independent SQL
 * (`orderedContactCount()`), the client count and every field from
 * `ClientPlanner` over the legacy rows.
 *
 * There are **no monetary fields** in clients, so there is no sum to
 * reconcile; the report says so rather than leaving the line out. Text is
 * compared with `LIKE BINARY` because the app collation ignores diacritics
 * (CLAUDE.md). Output: counts and `legacy_contact_id` only.
 */
class ClientReconciler
{
    public function __construct(private readonly LegacyContactSource $legacy, private readonly ClientPlanner $planner) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;

        $prokat = $this->legacy->orderedContacts(ClientSource::Prokat);
        $shop = $this->legacy->orderedContacts(ClientSource::Shop);
        $plan = $this->planner->plan(
            $prokat,
            $shop,
            $this->legacy->phoneKeyPopulation(ClientSource::Prokat),
            $this->legacy->phoneKeyPopulation(ClientSource::Shop),
        );

        $report->info('-- Відбір: контакти, що мають хоч одне перенесене замовлення (P-68) --');
        $expectedIds = [];
        foreach ([ClientSource::Prokat, ClientSource::Shop] as $site) {
            $legacyOrdered = $this->legacy->orderedContactCount($site);
            $links = ClientLegacyLink::where('source', $site->value)->count();
            $report->check("{$site->value}: контактів із перенесеним замовленням (COUNT) = рядків походження", $legacyOrdered, $links);
            $report->check("{$site->value}: вибірка відбору = незалежний COUNT", $legacyOrdered, $plan->selected[$site->value]);
            $report->info(sprintf(
                '  %s: усього контактів %d, без перенесеного замовлення (не переносяться) %d; shop_customer рядків %d (інформаційно)',
                $site->value,
                $this->legacy->allContactCount($site),
                $this->legacy->allContactCount($site) - $legacyOrdered,
                $this->legacy->customerRowCount($site),
            ));
        }
        foreach ($plan->units as $unit) {
            foreach ($unit['members'] as $source => $id) {
                $expectedIds[$source][$id] = true;
            }
        }

        // P-68: the contacts whose every order is deleted/refunded, taken
        // from legacy `shop_order.state_id` — not from our `orders`, which
        // would make the check confirm itself. The store is not in this
        // expectation: its orders are not transferred yet and its clients
        // rest on a different ground.
        $onlyExcluded = $this->legacy->contactsOnlyInExcludedOrders();
        $present = 0;
        foreach (array_chunk($onlyExcluded, 500) as $chunk) {
            $present += ClientLegacyLink::where('source', ClientSource::Prokat->value)->whereIn('legacy_contact_id', $chunk)->count();
        }
        $report->info(sprintf('  prokat: контактів, чиї всі замовлення deleted/refunded (з легасі): %d', count($onlyExcluded)));
        $report->check('prokat: таких контактів у клієнтах (мають бути відсутні)', 0, $present);

        $report->info('-- Походження --');
        $report->check('рядків походження всього', $plan->selected['prokat'] + $plan->selected['shop'], ClientLegacyLink::count());
        $report->check(
            'жоден legacy_contact_id не перенесений двічі (рядків − різних пар)',
            0,
            ClientLegacyLink::count() - DB::table('client_legacy_links')->distinct()->count(DB::raw('CONCAT(source, ":", legacy_contact_id)')),
        );
        foreach (ClientSource::cases() as $site) {
            $have = ClientLegacyLink::where('source', $site->value)->pluck('legacy_contact_id')->map(fn ($id) => (int) $id)->all();
            $expected = array_keys($expectedIds[$site->value] ?? []);
            $missing = array_diff($expected, $have);
            $extra = array_diff($have, $expected);
            $report->check("{$site->value}: контактів із замовленням без походження", 0, count($missing));
            $report->check("{$site->value}: походжень без контакту із замовленням", 0, count($extra));
            if ($missing !== []) {
                $report->info('  без походження, legacy_contact_id: '.implode(', ', $missing));
            }
            if ($extra !== []) {
                $report->info('  зайве походження, legacy_contact_id: '.implode(', ', $extra));
            }
        }

        $report->info('-- Склеювання --');
        $selected = $plan->selected['prokat'] + $plan->selected['shop'];
        $report->check('клієнтів = контакти із замовленням − склеєні ('.$selected.' − '.$plan->merged.')', $selected - $plan->merged, $this->migrated()->count());
        $report->check('склеєних (клієнтів із двома походженнями)', $plan->merged, $this->clientsWithLinks(2));
        // P-167. A client without a legacy link is OURS (ADR 0029): clients
        // have no `legacy_id`, the link table is the only mark. "Zero clients
        // without a link" would turn red the day the owner creates a client,
        // and narrowing it to linked clients would be vacuous. What stays
        // meaningful: no MIGRATED order may point at a client without a link.
        // NOT caught here any more: an importer-made client with no link and
        // no migrated order looks exactly like one of ours. That defect is
        // caught by the importer itself (P-179): ClientImporter throws and
        // rolls the run back if a client it touched ends without a link.
        $own = Client::whereDoesntHave('legacyLinks')->count();
        $report->info("  власних клієнтів (без походження, ADR 0029): {$own} — не рахуються в перевірках нижче");
        $report->check(
            'клієнтів без походження, на яких посилається перенесене замовлення',
            0,
            DB::table('clients')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('client_legacy_links as l')->whereColumn('l.client_id', 'clients.id'))
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('orders as o')->whereColumn('o.customer_id', 'clients.id')->whereNotNull('o.legacy_id'))
                ->count(),
        );
        $report->check('клієнтів із трьома й більше походженнями', 0, $this->clientsWithLinksAtLeast(3));
        $report->check(
            'склеєних усередині одного сайту (клієнтів з двома походженнями одного джерела)',
            0,
            DB::table('client_legacy_links')->select('client_id')->groupBy('client_id', 'source')->havingRaw('COUNT(*) > 1')->get()->count(),
        );
        $report->check(
            'source_site: склеєні й прокатні = prokat',
            $plan->selected['prokat'],
            $this->migrated()->where('source_site', 'prokat')->count(),
        );
        $report->check('source_site: лише магазин = shop', $plan->selected['shop'] - $plan->merged, $this->migrated()->where('source_site', 'shop')->count());
        $report->info(sprintf(
            '  не склеєно через неоднозначність: ключів %d (контактів: прокат %d, магазин %d); спільний ключ усередині сайту: прокат %d, магазин %d контактів',
            $plan->ambiguousKeys, $plan->ambiguousContacts['prokat'], $plan->ambiguousContacts['shop'],
            $plan->sharedWithinSite['prokat'], $plan->sharedWithinSite['shop'],
        ));
        $report->info(sprintf(
            '  розбіжність полів: пар %d, за полями: %s; доповнено з магазину: пар %d, за полями: %s',
            $plan->divergentPairs, $this->fieldList($plan->divergentByField),
            $plan->gapFilledPairs, $this->fieldList($plan->gapFilledByField),
        ));

        $report->info('-- Телефон --');
        $withKey = $this->migrated()->whereNotNull('phone_key')->count();
        $expectedKeys = count(array_filter($plan->units, fn ($u) => $u['phone_key'] !== null));
        $report->check('клієнтів із phone_key', $expectedKeys, $withKey);
        $report->check(
            'phone_key = останні дев\'ять цифр phone (незалежний SQL), розбіжностей',
            0,
            $this->migratedTable()->whereRaw(
                "NOT (phone_key <=> IF(CHAR_LENGTH(REGEXP_REPLACE(phone, '[^0-9]', '')) >= 9, RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 9), NULL))"
            )->count(),
        );
        $report->info(sprintf(
            '  телефон без дев\'яти цифр (ключа немає, не склеюється): прокат %d, магазин %d; без телефону зовсім: прокат %d, магазин %d',
            $plan->shortPhone['prokat'], $plan->shortPhone['shop'], $plan->noPhone['prokat'], $plan->noPhone['shop'],
        ));

        $report->info('-- Пошта (P-94, wa_contact_emails; лише прокат, магазинна — з магазинною віхою) --');
        $legacyWithEmail = $this->legacy->orderedContactsWithEmailCount(ClientSource::Prokat);
        $expectedWithEmail = count(array_filter($plan->units, fn ($u) => $u['fields']['email'] !== null));
        $report->check('прокат: контактів із поштою й перенесеним замовленням (незалежний COUNT) = клієнтів із поштою', $legacyWithEmail, $this->migrated()->whereNotNull('email')->count());
        $report->check('клієнтів із поштою: очікування з легасі (планувальник) = у базі', $expectedWithEmail, $this->migrated()->whereNotNull('email')->count());
        $report->check('клієнтів із порожнім рядком замість пошти (мають бути NULL)', 0, $this->migrated()->where('email', '')->count());
        $report->check(
            'клієнтів із поштою, що мають лише магазинне походження (пошта магазину ще не переноситься)',
            0,
            $this->migratedTable()->whereNotNull('email')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('client_legacy_links as l')->whereColumn('l.client_id', 'clients.id')->where('l.source', 'prokat'))
                ->count(),
        );

        $report->info('-- Грошові поля --');
        $report->info('  у clients грошових полів немає; сум для звірки немає (замовлення — окрема картка)');

        $report->info('-- Значення полів (LIKE BINARY) --');
        $this->checkFields($report, $plan);
        $report->info(sprintf(
            '  значень у легасі, яким немає колонки (друге значення того ж поля): прокат %d, магазин %d — не переносяться',
            $plan->extraValues['prokat'], $plan->extraValues['shop'],
        ));

        return $report;
    }

    private function checkFields(ReconciliationReport $report, ClientPlan $plan): void
    {
        $linkClient = ClientLegacyLink::query()
            ->select(['source', 'legacy_contact_id', 'client_id'])->get()
            ->mapWithKeys(fn ($l) => [$l->source->value.':'.$l->legacy_contact_id => (int) $l->client_id]);

        $mismatched = [];
        $legacyLength = 0;
        foreach ($plan->units as $unit) {
            $first = array_key_first($unit['members']);
            $clientId = $linkClient[$first.':'.$unit['members'][$first]] ?? null;

            foreach ($unit['fields'] as $value) {
                $legacyLength += $value === null ? 0 : mb_strlen($value);
            }

            $query = DB::table('clients')->where('id', $clientId ?? 0)->where('source_site', $unit['source_site']);
            foreach ($unit['fields'] as $column => $value) {
                $value === null
                    ? $query->whereNull($column)
                    : $query->whereRaw("{$column} LIKE BINARY ?", [$this->escapeLike($value)]);
            }
            if (! $query->exists()) {
                $mismatched[] = $unit['members'][$first];
            }
        }

        $appLength = 0;
        foreach (ClientPlanner::COLUMNS as $column) {
            $appLength += (int) $this->migratedTable()->sum(DB::raw("CHAR_LENGTH({$column})"));
        }

        $report->check('клієнтів: усі поля збігаються побайтово', count($plan->units), count($plan->units) - count($mismatched));
        $report->check('сума довжин усіх текстових полів', $legacyLength, $appLength);
        if ($mismatched !== []) {
            $report->info('  розбіжність, legacy_contact_id (перше джерело клієнта): '.implode(', ', $mismatched));
        }
    }

    /** P-167. Clients with at least one legacy link: the ones the importer owns. */
    private function migrated(): Builder
    {
        return Client::whereHas('legacyLinks');
    }

    private function migratedTable(): \Illuminate\Database\Query\Builder
    {
        return DB::table('clients')->whereExists(
            fn ($q) => $q->selectRaw('1')->from('client_legacy_links as ml')->whereColumn('ml.client_id', 'clients.id')
        );
    }

    private function clientsWithLinks(int $n): int
    {
        return DB::table('client_legacy_links')->select('client_id')->groupBy('client_id')->havingRaw('COUNT(*) = ?', [$n])->get()->count();
    }

    private function clientsWithLinksAtLeast(int $n): int
    {
        return DB::table('client_legacy_links')->select('client_id')->groupBy('client_id')->havingRaw('COUNT(*) >= ?', [$n])->get()->count();
    }

    /** @param array<string, int> $byField */
    private function fieldList(array $byField): string
    {
        if ($byField === []) {
            return 'жодного (0)';
        }
        ksort($byField);

        return implode(', ', array_map(fn ($f, $n) => "{$f}={$n}", array_keys($byField), $byField));
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
