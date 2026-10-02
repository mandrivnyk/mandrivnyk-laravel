<?php

namespace App\Modules\Customers\Etl;

use App\Modules\Customers\Enums\ClientSource;
use Illuminate\Support\Collection;

/**
 * What the clients ETL needs from the two legacy databases — P-55,
 * docs/tasks/P-55-clients-etl.md. `LegacyContactRepository` is the real,
 * read-only implementation (`legacy_prokat` and `legacy_mandrivnyk`
 * connections, user `legacy_ro`); `Tests\Support\Customers\FakeLegacyContactSource`
 * is the fixture stand-in (CLAUDE.md: "Тести не ходять у легасі-базу").
 *
 * Personal data lives behind this interface: nothing that implements it may
 * print a field value, only counts and `legacy_contact_id`.
 */
interface LegacyContactSource
{
    /**
     * Contacts that have **at least one transferred order** (P-68, replacing
     * P-55's "any order"): for prokat an order outside `deleted`/`refunded`
     * (the orders ETL's scope), for the store any order, since its orders are
     * not transferred yet. One object per contact, ordered by id:
     * contact_id, name, phone, city, street, region, zip, country,
     * np_branch (all `?string`, raw as stored) and `extra_values` (int) —
     * how many further `wa_contact_data` rows of the same field the contact
     * has beyond the first by `sort`, which the clients table has no room for.
     *
     * @return Collection<int, object>
     */
    public function orderedContacts(ClientSource $site): Collection;

    /** `COUNT(DISTINCT shop_order.contact_id)` over the same scope, joined to `wa_contact`; independent of `orderedContacts()`. */
    public function orderedContactCount(ClientSource $site): int;

    /**
     * Prokat `wa_contact.id` whose orders are **all** `deleted`/`refunded` —
     * the contacts P-68 stops transferring. Independent SQL; the reconciler
     * proves none of them has a link.
     *
     * @return array<int, int>
     */
    public function contactsOnlyInExcludedOrders(): array;

    /** `COUNT(*)` of `wa_contact`. */
    public function allContactCount(ClientSource $site): int;

    /** `COUNT(*)` of `shop_customer`, information only: it counted one prokat contact the orders do not (P-55 report). */
    public function customerRowCount(ClientSource $site): int;
}
