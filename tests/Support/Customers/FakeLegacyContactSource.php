<?php

namespace Tests\Support\Customers;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Etl\LegacyContactSource;
use App\Modules\Customers\Etl\PhoneKey;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for the two legacy databases, P-55 — CLAUDE.md: "Тести не
 * ходять у легасі-базу". Every value is invented; none is taken from legacy.
 * Contacts added here are by definition contacts with a transferred order, the way
 * `LegacyContactRepository::orderedContacts()` returns them; `addUnordered()`
 * only widens the "all contacts" count the reconciler prints.
 */
class FakeLegacyContactSource implements LegacyContactSource
{
    /** @var array<string, array<int, array<string, mixed>>> */
    private array $contacts = ['prokat' => [], 'shop' => []];

    private array $unordered = ['prokat' => 0, 'shop' => 0];

    /** @var list<int> prokat contacts whose every order is deleted/refunded (P-68) */
    private array $onlyExcluded = [];

    /**
     * Contacts legacy still holds but we do not transfer. They are gone from
     * `orderedContacts()` and still counted by `phoneKeyPopulation()`, exactly
     * as in legacy: not transferring a contact does not unshare their number.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $notTransferred = ['prokat' => [], 'shop' => []];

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
        ?string $email = null,
    ): static {
        $this->contacts[$site->value][$id] = [
            'contact_id' => $id, 'name' => $name ?? '', 'phone' => $phone, 'city' => $city, 'street' => $street,
            'region' => $region, 'zip' => $zip, 'country' => $country, 'np_branch' => $npBranch,
            'email' => $site === ClientSource::Prokat ? $email : null,
            'extra_values' => $extraValues,
        ];

        return $this;
    }

    public function addUnordered(ClientSource $site, int $count): static
    {
        $this->unordered[$site->value] += $count;

        return $this;
    }

    /** A prokat contact whose every order is deleted or refunded: not selected, so not returned by `orderedContacts()`. */
    public function addOnlyExcluded(int $id): static
    {
        $this->onlyExcluded[] = $id;
        $this->unordered['prokat']++;

        return $this;
    }

    /** The contact's orders turn out all deleted: it leaves the selection (as a legacy status change would). */
    public function excludeAllOrders(ClientSource $site, int $id): static
    {
        $this->notTransferred[$site->value][$id] = $this->contacts[$site->value][$id];
        unset($this->contacts[$site->value][$id]);
        $this->onlyExcluded[] = $id;

        return $this;
    }

    public function contactsOnlyInExcludedOrders(): array
    {
        sort($this->onlyExcluded);

        return $this->onlyExcluded;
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

    public function changeEmail(ClientSource $site, int $id, ?string $email): static
    {
        $this->contacts[$site->value][$id]['email'] = $email;

        return $this;
    }

    public function orderedContactsWithEmailCount(ClientSource $site): int
    {
        return $site === ClientSource::Prokat
            ? count(array_filter($this->contacts['prokat'], fn ($row) => $row['email'] !== null))
            : 0;
    }

    public function phoneKeyPopulation(ClientSource $site): array
    {
        $population = [];
        foreach ($this->contacts[$site->value] + $this->notTransferred[$site->value] as $row) {
            $key = PhoneKey::of($row['phone']);
            if ($key !== null) {
                $population[$key] = ($population[$key] ?? 0) + 1;
            }
        }

        return $population;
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
