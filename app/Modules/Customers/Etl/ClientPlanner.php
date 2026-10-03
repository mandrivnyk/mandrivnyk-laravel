<?php

namespace App\Modules\Customers\Etl;

use App\Modules\Customers\Enums\ClientSource;
use Illuminate\Support\Collection;

/**
 * P-55, docs/tasks/P-55-clients-etl.md. Pure function from the two sets of
 * ordered legacy contacts to the client list. No database.
 *
 * Merge rule (owner's decisions 2026-10-01): across sites only, by
 * `phone_key`. **Never within one site** — 312 prokat contacts share a
 * number with another and whether that is a duplicate or a family is for a
 * person to judge. Two consequences, both deliberate:
 *   - a key is merged only when exactly one prokat contact and exactly one
 *     store contact carry it. If either side has several, a merge would
 *     join two same-site contacts through the third, which is exactly the
 *     within-site merge that is forbidden; the whole key is left unmerged
 *     and counted (`ambiguousKeys`).
 *   - a contact without a nine-digit key cannot merge at all.
 *
 * E-mail (P-94) is a field like the others but prokat-only for now (see
 * `normalise()`); it is stored exactly as legacy has it, no case folding.
 *
 * Field conflicts: prokat wins. A conflict is both sides filled and
 * different (exact comparison). A field blank in prokat and filled in the
 * store is filled from the store ("максимум полів") and counted separately
 * as `gap_filled`, never mixed into the conflict count.
 */
class ClientPlanner
{
    public const COLUMNS = ['name', 'phone', 'email', 'city', 'street', 'region', 'zip', 'country', 'np_branch'];

    /**
     * @param  Collection<int, object>  $prokat
     * @param  Collection<int, object>  $shop
     * @param  array<string, int>  $prokatPopulation  key => contacts carrying it in legacy
     * @param  array<string, int>  $shopPopulation
     */
    public function plan(Collection $prokat, Collection $shop, array $prokatPopulation, array $shopPopulation): ClientPlan
    {
        $plan = new ClientPlan;
        $p = $this->normalise($prokat, ClientSource::Prokat, $plan);
        $s = $this->normalise($shop, ClientSource::Shop, $plan);

        $prokatByKey = $this->groupByKey($p);
        $shopByKey = $this->groupByKey($s);

        foreach ([ClientSource::Prokat->value => $prokatByKey, ClientSource::Shop->value => $shopByKey] as $site => $groups) {
            foreach ($groups as $members) {
                if (count($members) > 1) {
                    $plan->sharedWithinSite[$site] += count($members);
                }
            }
        }

        $partner = [];   // prokat contact_id => shop contact
        $paired = [];    // shop contact_id => true
        foreach ($prokatByKey as $key => $prokatMembers) {
            $shopMembers = $shopByKey[$key] ?? null;
            if ($shopMembers === null) {
                continue;
            }
            // The counts that decide are legacy's, not the selection's (P-68,
            // owner 2026-10-02): a key shared by seven prokat contacts stays
            // shared after six of them are dropped, so dropping them must not
            // turn it into a merge.
            // A key absent from the population is not evidence of anything, so
            // it fails closed: no merge. Falling back to the selection's own
            // counts would quietly restore the behaviour this rule removes.
            if (($prokatPopulation[$key] ?? 0) === 1 && ($shopPopulation[$key] ?? 0) === 1) {
                $partner[$prokatMembers[0]['contact_id']] = $shopMembers[0];
                $paired[$shopMembers[0]['contact_id']] = true;
            } else {
                $plan->ambiguousKeys++;
                $plan->ambiguousContacts['prokat'] += count($prokatMembers);
                $plan->ambiguousContacts['shop'] += count($shopMembers);
            }
        }

        foreach ($p as $contact) {
            $other = $partner[$contact['contact_id']] ?? null;
            $plan->units[] = $other === null
                ? $this->single($contact, ClientSource::Prokat)
                : $this->pair($contact, $other, $plan);
        }
        foreach ($s as $contact) {
            if (! isset($paired[$contact['contact_id']])) {
                $plan->units[] = $this->single($contact, ClientSource::Shop);
            }
        }

        $plan->merged = count($partner);

        return $plan;
    }

    /** @return list<array<string, mixed>> */
    private function normalise(Collection $contacts, ClientSource $site, ClientPlan $plan): array
    {
        $out = [];
        foreach ($contacts as $row) {
            $fields = [];
            foreach (self::COLUMNS as $column) {
                $value = $row->{$column} ?? null;
                $fields[$column] = ($value === null || trim($value) === '') ? null : $value;
            }
            // P-94: e-mail is carried for prokat only. The store's addresses
            // arrive with the store milestone; until then a merged client
            // takes none from the store, and a store client has none.
            if ($site === ClientSource::Shop) {
                $fields['email'] = null;
            }
            $key = PhoneKey::of($fields['phone']);
            if ($key === null) {
                $fields['phone'] === null ? $plan->noPhone[$site->value]++ : $plan->shortPhone[$site->value]++;
            }
            $plan->extraValues[$site->value] += (int) ($row->extra_values ?? 0);
            $plan->selected[$site->value]++;
            $out[] = ['contact_id' => (int) $row->contact_id, 'fields' => $fields, 'key' => $key];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $contacts
     * @return array<string, list<array<string, mixed>>>
     */
    private function groupByKey(array $contacts): array
    {
        $groups = [];
        foreach ($contacts as $contact) {
            if ($contact['key'] !== null) {
                $groups[$contact['key']][] = $contact;
            }
        }

        return $groups;
    }

    private function single(array $contact, ClientSource $site): array
    {
        return [
            'members' => [$site->value => $contact['contact_id']],
            'fields' => $contact['fields'],
            'phone_key' => $contact['key'],
            'source_site' => $site->value,
            'divergent' => [],
            'gap_filled' => [],
        ];
    }

    private function pair(array $prokat, array $shop, ClientPlan $plan): array
    {
        $fields = [];
        $divergent = [];
        $gapFilled = [];
        foreach (self::COLUMNS as $column) {
            $a = $prokat['fields'][$column];
            $b = $shop['fields'][$column];
            if ($a === null && $b !== null) {
                $fields[$column] = $b;
                $gapFilled[] = $column;
            } else {
                $fields[$column] = $a;
                if ($a !== null && $b !== null && $a !== $b) {
                    $divergent[] = $column;
                }
            }
        }

        if ($divergent !== []) {
            $plan->divergentPairs++;
            foreach ($divergent as $column) {
                $plan->divergentByField[$column] = ($plan->divergentByField[$column] ?? 0) + 1;
            }
        }
        if ($gapFilled !== []) {
            $plan->gapFilledPairs++;
            foreach ($gapFilled as $column) {
                $plan->gapFilledByField[$column] = ($plan->gapFilledByField[$column] ?? 0) + 1;
            }
        }

        return [
            'members' => [ClientSource::Prokat->value => $prokat['contact_id'], ClientSource::Shop->value => $shop['contact_id']],
            'fields' => $fields,
            'phone_key' => $prokat['key'],
            'source_site' => ClientSource::Prokat->value,
            'divergent' => $divergent,
            'gap_filled' => $gapFilled,
        ];
    }
}
