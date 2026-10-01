<?php

namespace App\Modules\Customers\Etl;

/**
 * Result of `ClientPlanner::plan()`: what the clients table must look like,
 * derived from legacy alone. Counts and legacy ids only (personal data).
 */
class ClientPlan
{
    /**
     * One entry per client to exist: `members` (source value => legacy_contact_id,
     * prokat first), `fields` (the resolved column values), `phone_key`,
     * `source_site`, `divergent` and `gap_filled` (lists of column names).
     *
     * @var list<array<string, mixed>>
     */
    public array $units = [];

    /** @var array<string, int> */
    public array $selected = ['prokat' => 0, 'shop' => 0];

    public int $merged = 0;

    /** Phone keys present on both sites but not 1:1 — left unmerged for a human. */
    public int $ambiguousKeys = 0;

    /** Contacts inside those ambiguous keys, per site. */
    public array $ambiguousContacts = ['prokat' => 0, 'shop' => 0];

    /** Contacts whose phone yields no nine-digit key: has a phone, but too short. */
    public array $shortPhone = ['prokat' => 0, 'shop' => 0];

    /** Contacts with no phone at all (or only blank). */
    public array $noPhone = ['prokat' => 0, 'shop' => 0];

    /** Contacts that share a phone key with another contact of the same site (not merged). */
    public array $sharedWithinSite = ['prokat' => 0, 'shop' => 0];

    public int $divergentPairs = 0;

    /** @var array<string, int> column => pairs where both sides filled and different */
    public array $divergentByField = [];

    public int $gapFilledPairs = 0;

    /** @var array<string, int> column => pairs where prokat was blank and shop supplied it */
    public array $gapFilledByField = [];

    /** Extra `wa_contact_data` values of the same field that have no column to go to. */
    public array $extraValues = ['prokat' => 0, 'shop' => 0];

    public function clientCount(): int
    {
        return count($this->units);
    }
}
