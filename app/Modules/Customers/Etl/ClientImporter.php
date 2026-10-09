<?php

namespace App\Modules\Customers\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use Illuminate\Support\Facades\DB;

/**
 * `customers:clients:import` — P-55, docs/tasks/P-55-clients-etl.md.
 *
 * Idempotent through **origin, not phone**: a client is found through
 * `client_legacy_links` by (source, legacy_contact_id). A phone corrected in
 * legacy therefore updates the client instead of creating a second one.
 * Every run makes the table equal to what `ClientPlanner` derives from
 * legacy, so a changed merge decision is followed in both directions:
 *   - two clients that now match across sites become one (the prokat
 *     client survives, the other loses its link and, if left with none, is
 *     removed);
 *   - a merged client whose members no longer match is split (the prokat
 *     member keeps the client, the other gets a new one).
 * Clients are never deleted for any other reason, and links whose contact
 * is no longer selected are counted (`staleLinks`) but left alone: "не
 * чистити нічого". That covers both a contact that lost its orders and the
 * prokat contacts dropped by P-68 (all orders deleted/refunded) — their
 * removal from a database that already holds them is a deliberate manual
 * step, not a side effect of a re-run; the re-run only guarantees they are
 * not created again. Store clients are never touched on this ground.
 * Orders are not imported here.
 *
 * P-179. The importer vouches for its own rows: before the transaction
 * commits, every client this run created or kept must have a link, else the
 * run throws and the whole transaction rolls back (nothing half-written
 * survives). The reconciler no longer sees a link-less client with no
 * transferred order (P-167, ADR 0029: a client we created ourselves has no
 * link by definition), so this is where "client created, link not" is caught.
 * Clients created outside the import are not in the check: it covers only
 * the ids this run touched.
 */
class ClientImporter
{
    public function __construct(private readonly LegacyContactSource $legacy, private readonly ClientPlanner $planner) {}

    public function import(): ClientImportSummary
    {
        $summary = new ClientImportSummary;

        DB::transaction(function () use ($summary) {
            $plan = $this->planner->plan(
                $this->legacy->orderedContacts(ClientSource::Prokat),
                $this->legacy->orderedContacts(ClientSource::Shop),
                $this->legacy->phoneKeyPopulation(ClientSource::Prokat),
                $this->legacy->phoneKeyPopulation(ClientSource::Shop),
            );
            $summary->plan = $plan;

            // "source:legacy_contact_id" => client_id
            $links = [];
            foreach (ClientLegacyLink::query()->get(['client_id', 'source', 'legacy_contact_id']) as $link) {
                $links[$link->source->value.':'.$link->legacy_contact_id] = (int) $link->client_id;
            }

            $claimed = [];
            $touchedOld = [];

            foreach ($plan->units as $unit) {
                $anchor = null;
                foreach ($unit['members'] as $source => $contactId) {
                    $existing = $links[$source.':'.$contactId] ?? null;
                    if ($existing !== null && ! isset($claimed[$existing])) {
                        $anchor = Client::find($existing);
                        break;
                    }
                }

                $values = $unit['fields'] + ['phone_key' => $unit['phone_key'], 'source_site' => $unit['source_site']];
                if ($anchor === null) {
                    $anchor = Client::create($values);
                    $summary->created++;
                } else {
                    $anchor->fill($values)->save();
                    $anchor->wasChanged() ? $summary->updated++ : $summary->unchanged++;
                }
                $claimed[$anchor->id] = true;

                foreach ($unit['members'] as $source => $contactId) {
                    $key = $source.':'.$contactId;
                    $current = $links[$key] ?? null;
                    if ($current === $anchor->id) {
                        continue;
                    }
                    if ($current === null) {
                        ClientLegacyLink::create(['client_id' => $anchor->id, 'source' => $source, 'legacy_contact_id' => $contactId]);
                        $summary->linksCreated++;
                    } else {
                        ClientLegacyLink::where('source', $source)->where('legacy_contact_id', $contactId)->update(['client_id' => $anchor->id]);
                        $touchedOld[$current] = true;
                        $summary->linksRepointed++;
                    }
                    $links[$key] = $anchor->id;
                }
            }

            foreach (array_keys($touchedOld) as $oldId) {
                if (! ClientLegacyLink::where('client_id', $oldId)->exists()) {
                    Client::whereKey($oldId)->delete();
                    $summary->orphansRemoved++;
                }
            }

            $this->assertEveryTouchedClientIsLinked(array_keys($claimed));

            $planned = [];
            foreach ($plan->units as $unit) {
                foreach ($unit['members'] as $source => $contactId) {
                    $planned[$source.':'.$contactId] = true;
                }
            }
            $summary->staleLinks = count(array_diff_key($links, $planned));
        });

        return $summary;
    }

    /** @param list<int> $clientIds */
    private function assertEveryTouchedClientIsLinked(array $clientIds): void
    {
        $linked = [];
        foreach (array_chunk($clientIds, 500) as $chunk) {
            foreach (ClientLegacyLink::whereIn('client_id', $chunk)->distinct()->pluck('client_id') as $id) {
                $linked[(int) $id] = true;
            }
        }
        $bare = array_values(array_filter($clientIds, fn ($id) => ! isset($linked[$id])));
        if ($bare !== []) {
            throw new \RuntimeException(sprintf(
                'Client import aborted and rolled back: %d client(s) would be left without a legacy link (client ids: %s).',
                count($bare), implode(', ', array_slice($bare, 0, 20)),
            ));
        }
    }
}
