<?php

namespace App\Modules\Customers\Etl;

use App\Modules\Customers\Enums\ClientSource;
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

    private function hasOrder(Builder $query, string $contactIdColumn): Builder
    {
        return $query->whereExists(
            fn ($q) => $q->selectRaw('1')->from('shop_order as o')->whereColumn('o.contact_id', $contactIdColumn)
        );
    }

    public function orderedContacts(ClientSource $site): Collection
    {
        $connection = $this->connection($site);

        $contacts = $this->hasOrder($connection->table('wa_contact as c'), 'c.id')
            ->select(['c.id', 'c.name'])
            ->orderBy('c.id')
            ->get();

        $dataRows = $this->hasOrder($connection->table('wa_contact_data as d'), 'd.contact_id')
            ->whereIn('d.field', array_keys(self::FIELDS))
            ->select(['d.contact_id', 'd.field', 'd.value'])
            ->orderBy('d.contact_id')->orderBy('d.field')->orderBy('d.sort')->orderBy('d.id')
            ->get();

        $byContact = [];
        foreach ($dataRows as $row) {
            $byContact[(int) $row->contact_id][$row->field][] = $row->value;
        }

        return $contacts->map(function ($contact) use ($byContact) {
            $values = $byContact[(int) $contact->id] ?? [];
            $out = ['contact_id' => (int) $contact->id, 'name' => $contact->name];
            $extra = 0;
            foreach (self::FIELDS as $field => $column) {
                $out[$column] = $values[$field][0] ?? null;
                $extra += max(0, count($values[$field] ?? []) - 1);
            }
            $out['extra_values'] = $extra;

            return (object) $out;
        })->values();
    }

    public function orderedContactCount(ClientSource $site): int
    {
        return (int) $this->connection($site)->table('shop_order as o')
            ->join('wa_contact as c', 'c.id', '=', 'o.contact_id')
            ->distinct()
            ->count('o.contact_id');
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
