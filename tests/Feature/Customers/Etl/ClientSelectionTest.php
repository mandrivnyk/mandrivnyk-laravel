<?php

namespace Tests\Feature\Customers\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Etl\ClientImporter;
use App\Modules\Customers\Etl\ClientPlanner;
use App\Modules\Customers\Etl\ClientReconciler;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Customers\FakeLegacyContactSource;
use Tests\TestCase;

/**
 * P-68, docs/tasks/P-68-client-rule-alignment.md. One rule: a client is
 * transferred when at least one of their orders is transferred. In the fake
 * source a contact added with `addContact()` has such an order; one added
 * with `addOnlyExcluded()` has only deleted/refunded orders. All data invented.
 */
class ClientSelectionTest extends TestCase
{
    use RefreshDatabase;

    private function import(FakeLegacyContactSource $source)
    {
        return (new ClientImporter($source, new ClientPlanner))->import();
    }

    private function fixture(): FakeLegacyContactSource
    {
        return (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, name: 'Живий Один', phone: '0501112233')
            ->addContact(ClientSource::Prokat, 2, name: 'Змішаний', phone: '0671112233')   // one kept order, one deleted
            ->addOnlyExcluded(3)
            ->addOnlyExcluded(4)
            ->addContact(ClientSource::Shop, 7, name: 'Магазинний без прокату', phone: '0931112233')
            ->addContact(ClientSource::Shop, 8, name: 'Склеєний', phone: '0991112233')
            ->addContact(ClientSource::Prokat, 5, name: 'Склеєний', phone: '+380991112233');
    }

    public function test_a_client_whose_every_order_is_deleted_is_not_transferred(): void
    {
        $this->import($this->fixture());

        foreach ([3, 4] as $id) {
            $this->assertFalse(ClientLegacyLink::where('source', 'prokat')->where('legacy_contact_id', $id)->exists());
        }
        $this->assertSame(5, ClientLegacyLink::count());
        $this->assertSame(4, Client::count());
    }

    public function test_a_client_with_one_kept_and_one_deleted_order_is_transferred(): void
    {
        $this->import($this->fixture());

        $this->assertTrue(ClientLegacyLink::where('source', 'prokat')->where('legacy_contact_id', 2)->exists());
    }

    public function test_a_store_client_without_prokat_orders_stays(): void
    {
        $this->import($this->fixture());

        $client = ClientLegacyLink::where('source', 'shop')->where('legacy_contact_id', 7)->firstOrFail()->client;
        $this->assertSame(ClientSource::Shop, $client->source_site);
    }

    public function test_a_merged_client_keeps_both_origins(): void
    {
        $this->import($this->fixture());

        $client = ClientLegacyLink::where('source', 'shop')->where('legacy_contact_id', 8)->firstOrFail()->client;
        $this->assertSame(['prokat', 'shop'], $client->legacyLinks->map(fn ($l) => $l->source->value)->sort()->values()->all());
    }

    /** The proof the rule is fixed rather than rows deleted by hand: a re-run does not bring them back, and changes nothing. */
    public function test_a_rerun_does_not_bring_the_dropped_clients_back_and_changes_nothing(): void
    {
        $source = $this->fixture();
        $this->import($source);
        $before = [Client::count(), ClientLegacyLink::count(), Client::pluck('updated_at', 'id')->map(fn ($d) => (string) $d)->all()];

        $second = $this->import($source);

        $this->assertSame(0, $second->created);
        $this->assertSame(0, $second->updated);
        $this->assertSame(0, $second->linksCreated);
        $this->assertSame($before, [Client::count(), ClientLegacyLink::count(), Client::pluck('updated_at', 'id')->map(fn ($d) => (string) $d)->all()]);
        $this->assertFalse(ClientLegacyLink::where('source', 'prokat')->whereIn('legacy_contact_id', [3, 4])->exists());
    }

    /** Rows already present from the old rule stay until a person removes them (counted, not touched); the store is never in that count. */
    public function test_rows_from_the_old_rule_are_counted_as_stale_and_not_recreated(): void
    {
        $source = $this->fixture();
        $this->import($source);
        $client = Client::create(['name' => 'Давній', 'source_site' => 'prokat']);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => 'prokat', 'legacy_contact_id' => 3]);

        $summary = $this->import($source);

        $this->assertSame(1, $summary->staleLinks);
        $this->assertSame(0, $summary->created);
        $this->assertSame(1, ClientLegacyLink::where('source', 'prokat')->where('legacy_contact_id', 3)->count());
    }

    public function test_a_contact_losing_its_last_kept_order_leaves_the_selection(): void
    {
        $source = $this->fixture();
        $summary = $this->import($source);
        $this->assertSame(3, $summary->plan->selected['prokat']);

        $source->excludeAllOrders(ClientSource::Prokat, 1);
        $summary = $this->import($source);

        $this->assertSame(1, $summary->staleLinks);
        $this->assertSame(0, $summary->created);
    }

    /**
     * A merged client whose prokat half is no longer selected keeps its store
     * origin (no origin is lost), reverts to a store client, and the dropped
     * prokat link is left as a counted stale row for a person to remove.
     */
    public function test_a_merged_client_whose_prokat_half_is_dropped_keeps_the_store_origin(): void
    {
        $source = $this->fixture();
        $this->import($source);
        $clientId = ClientLegacyLink::where('source', 'shop')->where('legacy_contact_id', 8)->value('client_id');

        $source->excludeAllOrders(ClientSource::Prokat, 5);
        $summary = $this->import($source);

        $this->assertSame(1, $summary->staleLinks);
        $link = ClientLegacyLink::where('source', 'shop')->where('legacy_contact_id', 8)->firstOrFail();
        $this->assertSame($clientId, $link->client_id);
        $this->assertSame(ClientSource::Shop, $link->client->source_site);
        $this->assertSame(0, $summary->created);
    }

    /**
     * Owner's decision of 2026-10-02. A number shared by several prokat
     * contacts is shared whether or not we transfer their orders. Dropping
     * all but one of them removes our view of the sharing, not the sharing,
     * so the key must stay ambiguous and the store contact must stay alone.
     * Judged on the survivors instead, our statements about who is who would
     * depend on which orders we chose to keep — two independent axes.
     */
    public function test_culling_contacts_does_not_make_an_ambiguous_key_unambiguous(): void
    {
        $source = (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 10, name: 'Спільний номер А', phone: '0661112233')
            ->addContact(ClientSource::Prokat, 11, name: 'Спільний номер Б', phone: '+38 (066) 111-22-33')
            ->addContact(ClientSource::Shop, 20, name: 'Магазинний', phone: '0661112233');

        $this->import($source);
        $this->assertSame(0, $this->gluedCount(), 'an ambiguous key never merges');

        $source->excludeAllOrders(ClientSource::Prokat, 11);
        $this->import($source);

        $this->assertSame(0, $this->gluedCount(), 'the cull must not weld the survivor to the store contact');
        $this->assertSame(
            1,
            ClientLegacyLink::where('source', ClientSource::Shop->value)->where('legacy_contact_id', 20)->count(),
            'the store contact keeps its own origin and its own client',
        );
    }

    private function gluedCount(): int
    {
        return ClientLegacyLink::query()
            ->selectRaw('client_id')->groupBy('client_id')->havingRaw('COUNT(*) > 1')
            ->get()->count();
    }

    public function test_the_reconciliation_is_green_and_does_not_call_store_clients_surplus(): void
    {
        $source = $this->fixture();
        $this->import($source);

        $report = (new ClientReconciler($source, new ClientPlanner))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $this->assertStringContainsString('чиї всі замовлення deleted/refunded (з легасі): 2', implode("\n", $report->lines));
    }

    public function test_the_reconciliation_goes_red_when_a_dropped_client_is_present(): void
    {
        $source = $this->fixture();
        $this->import($source);
        $client = Client::create(['name' => 'Давній', 'source_site' => 'prokat']);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => 'prokat', 'legacy_contact_id' => 3]);

        $report = (new ClientReconciler($source, new ClientPlanner))->run();

        $this->assertFalse($report->ok);
        $text = implode("\n", array_filter($report->lines, fn ($l) => str_starts_with($l, '[MISMATCH]')));
        $this->assertStringContainsString('таких контактів у клієнтах', $text);
    }
}
