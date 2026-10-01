<?php

namespace Tests\Support\Customers;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Etl\LegacyContactSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for the two legacy databases, P-55 — CLAUDE.md: "Тести не
 * ходять у легасі-базу". Every value is invented; none is taken from legacy.
 * Contacts added here are by definition contacts with an order, the way
 * `LegacyContactRepository::orderedContacts()` returns them; `addUnordered()`
 * only widens the "all contacts" count the reconciler prints.
 */
class FakeLegacyContactSource implements LegacyContactSource
{
    /** @var array<string, array<int, array<string, mixed>>> */
    private array $contacts = ['prokat' => [], 'shop' => []];

    private array $unordered = ['prokat' => 0, 'shop' => 0];

    public function addContact(
        ClientSource $site,
        int $id,
        ?string $name = null,
        ?string $phone = null,
        ?string $city = null,
        ?string $street = null,
        ?string $region = null,
        ?string $zip = null,
        ?string $country = null,
        ?string $npBranch = null,
        int $extraValues = 0,
    ): static {
        $this->contacts[$site->value][$id] = [
            'contact_id' => $id, 'name' => $name ?? '', 'phone' => $phone, 'city' => $city, 'street' => $street,
            'region' => $region, 'zip' => $zip, 'country' => $country, 'np_branch' => $npBranch,
            'extra_values' => $extraValues,
        ];

        return $this;
    }

    public function addUnordered(ClientSource $site, int $count): static
    {
        $this->unordered[$site->value] += $count;

        return $this;
    }

    public function changePhone(ClientSource $site, int $id, ?string $phone): static
    {
        $this->contacts[$site->value][$id]['phone'] = $phone;

        return $this;
    }

    public function orderedContacts(ClientSource $site): Collection
    {
        $rows = $this->contacts[$site->value];
        ksort($rows);

        return collect($rows)->map(fn ($row) => (object) $row)->values();
    }

    public function orderedContactCount(ClientSource $site): int
    {
        return count($this->contacts[$site->value]);
    }

    public function allContactCount(ClientSource $site): int
    {
        return count($this->contacts[$site->value]) + $this->unordered[$site->value];
    }

    public function customerRowCount(ClientSource $site): int
    {
        return count($this->contacts[$site->value]);
    }
}
