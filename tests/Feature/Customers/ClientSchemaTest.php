<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-54: structure of clients and client_legacy_links per
 * docs/architecture/clients-schema.md. Shape only.
 */
class ClientSchemaTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array<string, mixed>> */
    private function columns(string $table): array
    {
        return collect(Schema::getColumns($table))->keyBy('name')->all();
    }

    /** @return array<string, string> */
    private function foreignKeys(string $table): array
    {
        return collect(Schema::getForeignKeys($table))
            ->mapWithKeys(fn ($fk) => [$fk['columns'][0] => $fk['foreign_table']])
            ->all();
    }

    public function test_each_table_has_exactly_the_documented_columns(): void
    {
        $expected = [
            'clients' => ['id', 'name', 'phone', 'phone_key', 'email', 'city', 'street', 'region', 'zip', 'country',
                'np_branch', 'source_site', 'comment', 'created_at', 'updated_at'],
            'client_legacy_links' => ['id', 'client_id', 'source', 'legacy_contact_id'],
        ];
        foreach ($expected as $table => $names) {
            $actual = array_keys($this->columns($table));
            sort($names);
            sort($actual);
            $this->assertSame($names, $actual, "$table columns");
        }
    }

    public function test_types_and_nullability(): void
    {
        $clients = $this->columns('clients');
        $this->assertSame('varchar(16)', $clients['source_site']['type']);
        $this->assertSame('varchar(9)', $clients['phone_key']['type']);
        $this->assertSame('varchar(255)', $clients['email']['type']);
        $this->assertSame('text', $clients['comment']['type']);
        foreach ($clients as $name => $column) {
            if (in_array($name, ['id', 'created_at', 'updated_at'], true)) {
                continue;
            }
            $this->assertSame($name !== 'source_site', $column['nullable'], "clients.$name nullable");
        }

        $links = $this->columns('client_legacy_links');
        $this->assertSame('varchar(16)', $links['source']['type']);
        $this->assertStringContainsString('bigint', $links['legacy_contact_id']['type']);
        $this->assertStringContainsString('unsigned', $links['legacy_contact_id']['type']);
        foreach ($links as $name => $column) {
            $this->assertFalse($column['nullable'], "client_legacy_links.$name must be required");
        }
    }

    public function test_the_columns_the_document_rejects_are_absent(): void
    {
        foreach (['password', 'login', 'total_spent', 'number_of_orders', 'legacy_id'] as $name) {
            $this->assertFalse(Schema::hasColumn('clients', $name), "clients.$name must not exist");
        }
    }

    public function test_phone_key_is_indexed_but_not_unique(): void
    {
        $indexes = collect(Schema::getIndexes('clients'))->filter(fn ($i) => $i['columns'] === ['phone_key']);
        $this->assertCount(1, $indexes);
        $this->assertFalse($indexes->first()['unique']);
    }

    /** P-94: a shared family address must not break the import, so e-mail is not unique, like phone_key. */
    public function test_email_is_not_indexed_unique_and_two_clients_may_share_it(): void
    {
        foreach (Schema::getIndexes('clients') as $index) {
            $this->assertNotContains('email', $index['columns'], 'clients.email must carry no index');
        }
        Client::create(['name' => 'A', 'email' => 'family@example.test', 'source_site' => ClientSource::Prokat]);
        Client::create(['name' => 'B', 'email' => 'family@example.test', 'source_site' => ClientSource::Prokat]);

        $this->assertSame(2, Client::where('email', 'family@example.test')->count());
    }

    public function test_two_clients_may_share_a_phone_key(): void
    {
        Client::create(['name' => 'A', 'phone' => '+38 (050) 111-22-33', 'phone_key' => '501112233', 'source_site' => ClientSource::Prokat]);
        Client::create(['name' => 'B', 'phone' => '0501112233', 'phone_key' => '501112233', 'source_site' => ClientSource::Shop]);

        $this->assertSame(2, Client::where('phone_key', '501112233')->count());
    }

    public function test_a_client_needs_only_a_source_site(): void
    {
        $client = Client::create(['source_site' => ClientSource::Shop]);

        $this->assertSame(ClientSource::Shop, $client->fresh()->source_site);
        $this->assertNull($client->fresh()->phone_key);
    }

    public function test_the_source_and_legacy_contact_pair_is_unique(): void
    {
        $this->assertTrue(
            collect(Schema::getIndexes('client_legacy_links'))
                ->contains(fn ($i) => $i['unique'] && $i['columns'] === ['source', 'legacy_contact_id'])
        );

        $a = Client::create(['source_site' => ClientSource::Prokat]);
        $b = Client::create(['source_site' => ClientSource::Prokat]);
        ClientLegacyLink::create(['client_id' => $a->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => 10]);

        $this->expectException(QueryException::class);
        ClientLegacyLink::create(['client_id' => $b->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => 10]);
    }

    public function test_a_merged_client_has_two_links_and_the_same_id_on_two_sites_is_allowed(): void
    {
        $client = Client::create(['source_site' => ClientSource::Prokat]);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => 10]);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Shop, 'legacy_contact_id' => 10]);

        $this->assertCount(2, $client->legacyLinks);
        $this->assertSame($client->id, $client->legacyLinks->first()->client->id);
    }

    public function test_client_id_is_a_real_foreign_key(): void
    {
        $this->assertSame('clients', $this->foreignKeys('client_legacy_links')['client_id'] ?? null);
    }

    public function test_source_codes_fit_the_column(): void
    {
        foreach (ClientSource::cases() as $case) {
            $this->assertLessThanOrEqual(16, strlen($case->value));
        }
        $this->assertSame(['prokat', 'shop'], array_map(fn ($c) => $c->value, ClientSource::cases()));
    }

    /**
     * P-54 pinned the three order references BARE (`..._still_have_no_foreign_key`)
     * on purpose: the order tables had no clients to point to, and a key to
     * nothing cannot exist. P-62 turned them into keys; this test now pins
     * the decision (RESTRICT for the customer, CASCADE for booking and deposit).
     */
    public function test_the_three_order_references_are_real_foreign_keys(): void
    {
        $this->assertSame('clients', $this->foreignKeys('orders')['customer_id'] ?? null);
        $this->assertSame('orders', $this->foreignKeys('rental_bookings')['order_id'] ?? null);
        $this->assertSame('orders', $this->foreignKeys('deposits')['order_id'] ?? null);
    }
}
