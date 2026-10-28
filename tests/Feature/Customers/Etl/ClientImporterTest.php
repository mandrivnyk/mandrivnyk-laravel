<?php

namespace Tests\Feature\Customers\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Etl\ClientImporter;
use App\Modules\Customers\Etl\ClientPlan;
use App\Modules\Customers\Etl\ClientPlanner;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Support\Customers\FakeLegacyContactSource;
use Tests\TestCase;

/**
 * P-55, docs/tasks/P-55-clients-etl.md. All data here is invented.
 */
class ClientImporterTest extends TestCase
{
    use RefreshDatabase;

    private function run_(FakeLegacyContactSource $source)
    {
        return (new ClientImporter($source, new ClientPlanner))->import();
    }

    private function linkedClient(ClientSource $site, int $id): Client
    {
        return ClientLegacyLink::where('source', $site->value)->where('legacy_contact_id', $id)->firstOrFail()->client;
    }

    public function test_the_same_phone_on_both_sites_makes_one_client_with_two_origins(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, name: 'Тест Перший', phone: '+38 (050) 111-22-33')
            ->addContact(ClientSource::Shop, 7, name: 'Тест Перший', phone: '0501112233');

        $summary = $this->run_($source);

        $this->assertSame(1, Client::count());
        $this->assertSame(2, ClientLegacyLink::count());
        $this->assertSame(1, $summary->plan->merged);
        $client = $this->linkedClient(ClientSource::Shop, 7);
        $this->assertSame($client->id, $this->linkedClient(ClientSource::Prokat, 1)->id);
        $this->assertSame('501112233', $client->phone_key);
    }

    /** `source_site` of a merged client is `prokat`: docs/architecture/clients-schema.md, priority rule. */
    public function test_a_merged_client_is_marked_prokat_and_a_store_only_client_is_marked_shop(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, phone: '0501112233')
            ->addContact(ClientSource::Shop, 7, phone: '0501112233')
            ->addContact(ClientSource::Shop, 8, phone: '0679998877');

        $this->run_($source);

        $this->assertSame(ClientSource::Prokat, $this->linkedClient(ClientSource::Shop, 7)->source_site);
        $this->assertSame(ClientSource::Shop, $this->linkedClient(ClientSource::Shop, 8)->source_site);
    }

    public function test_the_same_phone_inside_one_site_is_never_merged(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, name: 'Один', phone: '0501112233')
            ->addContact(ClientSource::Prokat, 2, name: 'Інший', phone: '050 111 22 33')
            ->addContact(ClientSource::Shop, 7, phone: '0679998877')
            ->addContact(ClientSource::Shop, 8, phone: '(067) 999-88-77');

        $summary = $this->run_($source);

        $this->assertSame(4, Client::count());
        $this->assertSame(0, $summary->plan->merged);
        $this->assertSame(['prokat' => 2, 'shop' => 2], $summary->plan->sharedWithinSite);
        $this->assertNotSame($this->linkedClient(ClientSource::Prokat, 1)->id, $this->linkedClient(ClientSource::Prokat, 2)->id);
        $this->assertNotSame($this->linkedClient(ClientSource::Shop, 7)->id, $this->linkedClient(ClientSource::Shop, 8)->id);
    }

    public function test_a_key_that_is_not_one_to_one_across_sites_is_left_unmerged(): void
    {
        // Merging the store contact into either prokat contact would join the
        // two prokat contacts through it: a within-site merge by the back door.
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, phone: '0501112233')
            ->addContact(ClientSource::Prokat, 2, phone: '0501112233')
            ->addContact(ClientSource::Shop, 7, phone: '0501112233');

        $summary = $this->run_($source);

        $this->assertSame(3, Client::count());
        $this->assertSame(0, $summary->plan->merged);
        $this->assertSame(1, $summary->plan->ambiguousKeys);
        $this->assertSame(['prokat' => 2, 'shop' => 1], $summary->plan->ambiguousContacts);
    }

    public function test_a_phone_with_fewer_than_nine_digits_gets_no_key_and_never_merges(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, phone: '111-22-33')
            ->addContact(ClientSource::Shop, 7, phone: '1112233')
            ->addContact(ClientSource::Prokat, 2, phone: null)
            ->addContact(ClientSource::Shop, 8, phone: '');

        $summary = $this->run_($source);

        $this->assertSame(4, Client::count());
        $this->assertSame(0, Client::whereNotNull('phone_key')->count());
        $this->assertSame(0, $summary->plan->merged);
        $this->assertSame(['prokat' => 1, 'shop' => 1], $summary->plan->shortPhone);
        $this->assertSame(['prokat' => 1, 'shop' => 1], $summary->plan->noPhone);
        $this->assertSame('111-22-33', $this->linkedClient(ClientSource::Prokat, 1)->phone, 'raw phone is kept as written');
    }

    public function test_prokat_wins_a_conflict_and_the_conflicting_fields_are_counted(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, name: 'Ім’я прокату', phone: '0501112233', city: 'Київ', street: null, country: 'ua')
            ->addContact(ClientSource::Shop, 7, name: 'Ім’я магазину', phone: '0501112233', city: 'Буча', street: 'Вулиця Умовна', country: 'ua');

        $summary = $this->run_($source);

        $client = $this->linkedClient(ClientSource::Prokat, 1);
        $this->assertSame('Ім’я прокату', $client->name);
        $this->assertSame('Київ', $client->city);
        $this->assertSame('Вулиця Умовна', $client->street, 'blank in prokat, filled from the store');
        $this->assertSame(1, $summary->plan->divergentPairs);
        $this->assertSame(['city' => 1, 'name' => 1], $this->sorted($summary->plan->divergentByField));
        $this->assertSame(1, $summary->plan->gapFilledPairs);
        $this->assertSame(['street' => 1], $summary->plan->gapFilledByField);
    }

    public function test_a_pair_that_agrees_reports_zero_conflicts(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, name: 'Однаково', phone: '0501112233', city: 'Київ')
            ->addContact(ClientSource::Shop, 7, name: 'Однаково', phone: '0501112233', city: 'Київ');

        $summary = $this->run_($source);

        $this->assertSame(1, $summary->plan->merged);
        $this->assertSame(0, $summary->plan->divergentPairs);
        $this->assertSame([], $summary->plan->divergentByField);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, name: 'Перший', phone: '0501112233', city: 'Київ')
            ->addContact(ClientSource::Prokat, 2, name: 'Другий', phone: '0671112233')
            ->addContact(ClientSource::Shop, 7, name: 'Перший', phone: '0501112233')
            ->addContact(ClientSource::Shop, 8, name: 'Третій', phone: '0931112233');

        $this->run_($source);
        $before = [Client::orderBy('id')->get()->toArray(), ClientLegacyLink::orderBy('id')->get()->toArray()];

        $second = $this->run_($source);

        $this->assertSame($before, [Client::orderBy('id')->get()->toArray(), ClientLegacyLink::orderBy('id')->get()->toArray()]);
        $this->assertSame(0, $second->created);
        $this->assertSame(0, $second->updated);
        $this->assertSame(3, $second->unchanged);
        $this->assertSame(0, $second->linksCreated);
    }

    public function test_a_phone_changed_in_the_source_updates_the_client_instead_of_creating_another(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, name: 'Перший', phone: '0501112233');
        $this->run_($source);
        $clientId = $this->linkedClient(ClientSource::Prokat, 1)->id;

        $source->changePhone(ClientSource::Prokat, 1, '0679998877');
        $summary = $this->run_($source);

        $this->assertSame(1, Client::count());
        $this->assertSame(1, ClientLegacyLink::count());
        $this->assertSame(1, $summary->updated);
        $client = $this->linkedClient(ClientSource::Prokat, 1);
        $this->assertSame($clientId, $client->id);
        $this->assertSame('679998877', $client->phone_key);
    }

    public function test_two_clients_that_start_to_match_across_sites_become_one(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, phone: '0501112233')
            ->addContact(ClientSource::Shop, 7, phone: '0679998877');
        $this->run_($source);
        $this->assertSame(2, Client::count());
        $prokatClientId = $this->linkedClient(ClientSource::Prokat, 1)->id;

        $source->changePhone(ClientSource::Shop, 7, '0501112233');
        $summary = $this->run_($source);

        $this->assertSame(1, Client::count());
        $this->assertSame(1, $summary->orphansRemoved);
        $this->assertSame($prokatClientId, $this->linkedClient(ClientSource::Shop, 7)->id);
        $this->assertSame(2, ClientLegacyLink::count());
    }

    public function test_a_merged_client_whose_phones_part_is_split_again(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, phone: '0501112233')
            ->addContact(ClientSource::Shop, 7, phone: '0501112233');
        $this->run_($source);
        $this->assertSame(1, Client::count());
        $clientId = $this->linkedClient(ClientSource::Prokat, 1)->id;

        $source->changePhone(ClientSource::Shop, 7, '0679998877');
        $this->run_($source);

        $this->assertSame(2, Client::count());
        $this->assertSame($clientId, $this->linkedClient(ClientSource::Prokat, 1)->id, 'prokat keeps the client');
        $this->assertNotSame($clientId, $this->linkedClient(ClientSource::Shop, 7)->id);
        $this->assertSame(ClientSource::Shop, $this->linkedClient(ClientSource::Shop, 7)->source_site);
    }

    public function test_a_contact_that_lost_its_orders_is_counted_but_not_deleted(): void
    {
        $source = (new FakeLegacyContactSource)->addContact(ClientSource::Prokat, 1, phone: '0501112233');
        $this->run_($source);

        $empty = new FakeLegacyContactSource;
        $summary = $this->run_($empty);

        $this->assertSame(1, Client::count());
        $this->assertSame(1, $summary->staleLinks);
    }

    /** P-179: a unit that would create a client with no member is a run failure, rolled back whole. */
    public function test_a_client_that_would_be_left_without_a_link_aborts_and_rolls_the_run_back(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, phone: '0501112233')
            ->addContact(ClientSource::Prokat, 2, phone: '0679998877');
        $planner = new class extends ClientPlanner
        {
            public function plan(Collection $prokat, Collection $shop, array $prokatPopulation, array $shopPopulation): ClientPlan
            {
                $plan = parent::plan($prokat, $shop, $prokatPopulation, $shopPopulation);
                $plan->units[count($plan->units) - 1]['members'] = [];

                return $plan;
            }
        };

        try {
            (new ClientImporter($source, $planner))->import();
            $this->fail('The import must abort when a client is left without a link.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('without a legacy link', $e->getMessage());
        }

        $this->assertSame(0, Client::count());
        $this->assertSame(0, ClientLegacyLink::count());
    }

    /** P-179: a client we created ourselves (ADR 0029) has no link and neither trips nor is touched by the guard. */
    public function test_an_own_client_without_a_link_does_not_trip_the_guard_and_is_left_alone(): void
    {
        $own = Client::create(['name' => 'Власний Тест', 'phone' => '0931234567', 'phone_key' => '931234567', 'source_site' => ClientSource::Prokat]);
        $source = (new FakeLegacyContactSource)->addContact(ClientSource::Prokat, 1, phone: '0501112233');

        $summary = $this->run_($source);
        $again = $this->run_($source);

        $this->assertSame(1, $summary->created);
        $this->assertSame(0, $again->created);
        $this->assertSame(2, Client::count());
        $this->assertSame(0, ClientLegacyLink::where('client_id', $own->id)->count());
        $this->assertSame('Власний Тест', $own->fresh()->name);
    }

    /** @param array<string, int> $a */
    private function sorted(array $a): array
    {
        ksort($a);

        return $a;
    }

    /** P-94. Every address is invented. */
    public function test_prokat_email_is_carried_as_legacy_has_it_and_a_client_without_one_stays_null(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, phone: '0501112233', email: 'Ñina.Test@Example.test')
            ->addContact(ClientSource::Prokat, 2, phone: '0671112233')
            ->addContact(ClientSource::Prokat, 3, phone: '0931112233', email: 'Ñina.Test@Example.test');

        $this->run_($source);

        $this->assertTrue(Client::where('email', 'LIKE BINARY', 'Ñina.Test@Example.test')->exists());
        $this->assertSame('Ñina.Test@Example.test', $this->linkedClient(ClientSource::Prokat, 1)->email);
        $this->assertNull($this->linkedClient(ClientSource::Prokat, 2)->email);
        $this->assertSame(0, Client::where('email', '')->count());
        // a shared address is kept on both clients: no de-duplication, no merge
        $this->assertSame(3, Client::count());
        $this->assertSame(2, Client::where('email', 'Ñina.Test@Example.test')->count());
    }

    public function test_email_does_not_change_the_merge_and_a_store_email_is_not_imported(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, phone: '0501112233', email: 'prokat@example.test')
            ->addContact(ClientSource::Shop, 7, phone: '0501112233', email: 'other@example.test')
            ->addContact(ClientSource::Prokat, 2, phone: '0671112233', email: 'same@example.test')
            ->addContact(ClientSource::Shop, 8, phone: '0931112233', email: 'same@example.test')
            ->addContact(ClientSource::Prokat, 3, phone: '0991112233')
            ->addContact(ClientSource::Shop, 9, phone: '0991112233', email: 'storeonly@example.test');

        $summary = $this->run_($source);

        // merged by phone only: prokat 1 + shop 7 and prokat 3 + shop 9; same e-mail alone merges nothing
        $this->assertSame(2, $summary->plan->merged);
        $this->assertSame(4, Client::count());
        $this->assertSame('prokat@example.test', $this->linkedClient(ClientSource::Shop, 7)->email);
        $this->assertNull($this->linkedClient(ClientSource::Shop, 8)->email);
        $this->assertNull($this->linkedClient(ClientSource::Shop, 9)->email);
        $this->assertSame('same@example.test', $this->linkedClient(ClientSource::Prokat, 2)->email);
        $this->assertSame(0, $summary->plan->divergentPairs);
    }

    public function test_a_rerun_with_email_changes_nothing(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, phone: '0501112233', email: 'a@example.test')
            ->addContact(ClientSource::Prokat, 2, phone: '0671112233');

        $this->run_($source);
        $second = $this->run_($source);

        $this->assertSame(0, $second->created);
        $this->assertSame(0, $second->updated);
        $this->assertSame(2, $second->unchanged);
        $this->assertSame(2, Client::count());
        $this->assertSame(1, Client::whereNotNull('email')->count());
    }

    public function test_an_email_corrected_in_legacy_updates_the_same_client(): void
    {
        $source = (new FakeLegacyContactSource)->addContact(ClientSource::Prokat, 1, phone: '0501112233', email: 'old@example.test');
        $this->run_($source);

        $source->changeEmail(ClientSource::Prokat, 1, 'new@example.test');
        $summary = $this->run_($source);

        $this->assertSame(1, $summary->updated);
        $this->assertSame(1, Client::count());
        $this->assertSame('new@example.test', Client::first()->email);
    }
}
