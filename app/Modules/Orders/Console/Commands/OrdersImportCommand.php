<?php

namespace App\Modules\Orders\Console\Commands;

use App\Modules\Legacy\Etl\VanishedFromSource;
use App\Modules\Orders\Etl\OrderImporter;
use App\Modules\Orders\Etl\OrderReconciler;
use App\Modules\Orders\Etl\OrdersImportBlocked;
use Illuminate\Console\Command;

/**
 * P-59, docs/tasks/P-59-orders-etl.md. Requires the `legacy` compose profile
 * up (database `prokat`) and the catalogue, variants and clients already
 * imported. Prints counts and legacy ids only — never a name, a phone, an
 * address or a comment.
 */
class OrdersImportCommand extends Command
{
    protected $signature = 'orders:import
        {--verify : Run orders:verify immediately after importing}';

    protected $description = 'Import rental orders, items, bookings and creation events from the legacy prokat database';

    public function __construct(private readonly OrderImporter $importer, private readonly OrderReconciler $reconciler)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing orders from legacy-db (prokat)...');

        try {
            $s = $this->importer->import();
        } catch (OrdersImportBlocked $e) {
            $this->components->error($e->getMessage());
            $this->printIds('Orders without a client, shop_order.id', $e->ordersWithoutClient);
            $this->printIds('Rental rows with a bad quantity, shop_order_items.id', $e->badRentalQuantity);
            $this->printIds('Orders with an unknown sales channel, shop_order.id', $e->unknownChannel);
            $this->printIds('Log rows the event schema cannot hold, shop_order_log.id', $e->badEvents);
            $this->printIds('Orders without exactly one create row, shop_order.id', $e->ordersWithoutOneCreate);

            foreach ($e->unknownDelivery as $name => $ids) {
                $this->line(sprintf('  Unknown delivery method %s (%d orders), shop_order.id: %s', $name === '' ? '(empty string)' : "\"{$name}\"", count($ids), implode(', ', $ids)));
            }

            return self::FAILURE;
        }

        $this->components->info(sprintf('Orders: created %d, updated %d, unchanged %d', $s->ordersCreated, $s->ordersUpdated, $s->ordersUnchanged));
        $this->components->info(sprintf('Delivery written on migrated orders: method %d, city %d, address %d (the rest stay empty = unknown)', $s->deliveryMethodSet, $s->deliveryCitySet, $s->deliveryAddressSet));
        $this->components->info(sprintf('Items: created %d, updated %d, unchanged %d', $s->itemsCreated, $s->itemsUpdated, $s->itemsUnchanged));
        $this->components->info(sprintf(
            'Items written with empty catalogue keys (product not in our catalogue): rental %d, sale %d, total %d, in %d orders',
            $s->itemsWithoutCatalogueRental, $s->itemsWithoutCatalogueSale,
            $s->itemsWithoutCatalogueRental + $s->itemsWithoutCatalogueSale, $s->ordersWithoutCatalogueItems,
        ));
        $this->components->info(sprintf('Bookings: created %d, updated %d, unchanged %d', $s->bookingsCreated, $s->bookingsUpdated, $s->bookingsUnchanged));
        $this->components->info(sprintf('Events: created %d, updated %d, unchanged %d (creation events corrected in place: %d)', $s->eventsCreated, $s->eventsUpdated, $s->eventsUnchanged, $s->creationEventsCorrected));
        $this->components->info(sprintf('Events with a transition %d, without %d; by a legacy employee %d', $s->eventsWithTransition, $s->eventsWithoutTransition, $s->eventsWithLegacyActor));
        $this->components->info(sprintf('Stale events (no longer selected in legacy, left alone): %d', $s->staleEvents));
        $this->components->info(sprintf('Stale (no longer selected in legacy, left alone): orders %d, items %d, bookings %d', $s->staleOrders, $s->staleItems, $s->staleBookings));

        $exit = self::SUCCESS;
        if ($s->hasStale()) {
            // P-331, the rule in VanishedFromSource: an order holds money and history, the import never
            // removes one. It names them, leaves them, and ends red until the owner decides.
            $this->components->warn(VanishedFromSource::line('Orders no longer selected in legacy, left alone (shop_order.id)', $s->staleOrderIds));
            $this->line(VanishedFromSource::line('  items (shop_order_items.id)', $s->staleItemIds));
            $this->line(VanishedFromSource::line('  bookings (shop_prokat_order_items.id)', $s->staleBookingIds));
            $this->line(VanishedFromSource::line('  events (shop_order_log.id)', $s->staleEventIds));
            $this->components->error('The import does not remove orders, items, bookings or events: they hold money and history. The owner decides what happens to the rows above.');
            $exit = self::FAILURE;
        }

        if (! $this->option('verify')) {
            return $exit;
        }

        $this->newLine();
        $this->components->info('Running orders:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? $exit : self::FAILURE;
    }

    /** @param array<int, int> $ids */
    private function printIds(string $label, array $ids): void
    {
        if ($ids !== []) {
            $this->line(sprintf('  %s (%d): %s', $label, count($ids), implode(', ', $ids)));
        }
    }
}
