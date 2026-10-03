<?php

namespace App\Modules\Customers\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Orders\Etl\LegacyOrderRepository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to `wa_contact`/`wa_contact_data`/`shop_order` of both
 * legacy databases — P-55. Grants of `legacy_ro` are read-only, enforced by
 * the database. Contact fields live in `wa_contact_data` as
 * (contact_id, field, sort, value); the address fields all have
 * ext = 'shipping', and the Nova Poshta branch sits in the odd-named field
 * `address:vddlennya-5` (docs/architecture/clients-schema.md, `np_branch`).
 */
class LegacyContactRepository implements LegacyContactSource
{
    /** wa_contact_data.field => clients column */
    private const FIELDS = [
        'phone' => 'phone',
        'address:city' => 'city',
        'address:street' => 'street',
        'address:region' => 'region',
        'address:zip' => 'zip',
        'address:country' => 'country',
        'address:vddlennya-5' => 'np_branch',
    ];

    private function connection(ClientSource $site)
    {
        return DB::connection($site === ClientSource::Prokat ? 'legacy_prokat' : 'legacy_mandrivnyk');
    }

    /**
     * P-68: one rule — a contact is selected when at least one order of theirs
     * is transferred. For prokat that is the orders ETL's own scope
     * (`LegacyOrderRepository::SCOPE`, everything but `deleted`/`refunded`);
     * the condition is read from legacy `shop_order.state_id`, never from our
     * `orders`. For the store there is no orders ETL yet, so every order
     * counts (the store's orders are a later milestone; its clients stay).
     */
    private function hasOrder(Builder $query, string $contactIdColumn, ClientSource $site): Builder
    {
        return $query->whereExists(function ($q) use ($contactIdColumn, $site) {
            $q->selectRaw('1')->from('shop_order as o')->whereColumn('o.contact_id', $contactIdColumn);
            if ($site === ClientSource::Prokat) {
                $q->whereRaw(LegacyOrderRepository::SCOPE);
            }
        });
    }

    public function orderedContacts(ClientSource $site): Collection
    {
        $connection = $this->connection($site);

        $contacts = $this->hasOrder($connection->table('wa_contact as c'), 'c.id', $site)
            ->select(['c.id', 'c.name'])
            ->orderBy('c.id')
            ->get();

        $dataRows = $this->hasOrder($connection->table('wa_contact_data as d'), 'd.contact_id', $site)
            ->whereIn('d.field', array_keys(self::FIELDS))
            ->select(['d.contact_id', 'd.field', 'd.value'])
            ->orderBy('d.contact_id')->orderBy('d.field')->orderBy('d.sort')->orderBy('d.id')
            ->get();

        $byContact = [];
        foreach ($dataRows as $row) {
            $byContact[(int) $row->contact_id][$row->field][] = $row->value;
        }

        // P-94: e-mail lives in its own table, `wa_contact_emails`, not in
        // `wa_contact_data`; it is the first by `sort`, further ones are counted.
        // Prokat only: store addresses come with the store milestone.
        if ($site === ClientSource::Prokat) {
            $emailRows = $this->hasOrder($connection->table('wa_contact_emails as m'), 'm.contact_id', $site)
                ->select(['m.contact_id', 'm.email'])
                ->orderBy('m.contact_id')->orderBy('m.sort')->orderBy('m.id')
                ->get();
            foreach ($emailRows as $row) {
                $byContact[(int) $row->contact_id]['email'][] = $row->email;
            }
        }

        return $contacts->map(function ($contact) use ($byContact) {
            $values = $byContact[(int) $contact->id] ?? [];
            $out = ['contact_id' => (int) $contact->id, 'name' => $contact->name];
            $extra = 0;
            foreach (self::FIELDS + ['email' => 'email'] as $field => $column) {
                $out[$column] = $values[$field][0] ?? null;
                $extra += max(0, count($values[$field] ?? []) - 1);
            }
            $out['extra_values'] = $extra;

            return (object) $out;
        })->values();
    }

    public function orderedContactCount(ClientSource $site): int
    {
        $query = $this->connection($site)->table('shop_order as o')
            ->join('wa_contact as c', 'c.id', '=', 'o.contact_id');
        if ($site === ClientSource::Prokat) {
            $query->whereRaw(LegacyOrderRepository::SCOPE);
        }

        return (int) $query->distinct()->count('o.contact_id');
    }

    public function orderedContactsWithEmailCount(ClientSource $site): int
    {
        if ($site !== ClientSource::Prokat) {
            return 0;
        }

        return (int) $this->connection($site)->table('wa_contact_emails as m')
            ->join('wa_contact as c', 'c.id', '=', 'm.contact_id')
            ->whereExists(function ($q) {
                $q->selectRaw('1')->from('shop_order as o')->whereColumn('o.contact_id', 'm.contact_id')
                    ->whereRaw(LegacyOrderRepository::SCOPE);
            })
            ->distinct()->count('m.contact_id');
    }

    public function contactsOnlyInExcludedOrders(): array
    {
        return $this->connection(ClientSource::Prokat)->table('shop_order as o')
            ->join('wa_contact as c', 'c.id', '=', 'o.contact_id')
            ->whereRaw('NOT ('.LegacyOrderRepository::SCOPE.')')
            ->whereNotExists(
                fn ($q) => $q->selectRaw('1')->from('shop_order as k')
                    ->whereColumn('k.contact_id', 'o.contact_id')
                    ->whereRaw(str_replace('o.state_id', 'k.state_id', LegacyOrderRepository::SCOPE))
            )
            ->distinct()->orderBy('o.contact_id')
            ->pluck('o.contact_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Keys over **every** contact with any order, which is what judges a
     * number shared (see the interface). The phone value is taken the same
     * way `orderedContacts()` takes it — the first `phone` row by sort — and
     * normalised by {@see PhoneKey}, so the two can never drift apart.
     */
    public function phoneKeyPopulation(ClientSource $site): array
    {
        $rows = $this->connection($site)->table('wa_contact_data as d')
            ->whereExists(
                fn ($q) => $q->selectRaw('1')->from('shop_order as o')->whereColumn('o.contact_id', 'd.contact_id')
            )
            ->where('d.field', 'phone')
            ->select(['d.contact_id', 'd.value'])
            ->orderBy('d.contact_id')->orderBy('d.sort')->orderBy('d.id')
            ->get();

        $firstByContact = [];
        foreach ($rows as $row) {
            $firstByContact[(int) $row->contact_id] ??= $row->value;
        }

        $population = [];
        foreach ($firstByContact as $value) {
            $key = PhoneKey::of($value);
            if ($key !== null) {
                $population[$key] = ($population[$key] ?? 0) + 1;
            }
        }

        return $population;
    }

    public function allContactCount(ClientSource $site): int
    {
        return (int) $this->connection($site)->table('wa_contact')->count();
    }

    public function customerRowCount(ClientSource $site): int
    {
        return (int) $this->connection($site)->table('shop_customer')->count();
    }
}
