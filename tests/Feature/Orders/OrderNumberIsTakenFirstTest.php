<?php

namespace Tests\Feature\Orders;

use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\DeliveryCorrection;
use App\Modules\Orders\Actions\PlaceSiteRequest;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-449: six visitors sending a request at once were 10 orders and 50 errors (1020 "Record has changed since last read",
 * 1213 deadlock), measured on a base of its own with six processes, ten rounds. The cause is the ORDER of statements:
 * under REPEATABLE READ the first plain read of a transaction pins the snapshot, and the locking read that takes the
 * number, coming after it, meets a row another request has committed since. A test in one process cannot make two
 * requests meet, so this one holds the order itself: the first statement that touches a table, in the site's request
 * and in the manager's order, is the lock on the single row `order_number_lock`. Broken by removing the call in
 * PlaceSiteRequest (red); the six-process run is in the card's report.
 */
class OrderNumberIsTakenFirstTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @return list<string> the data statements of $run, in order, without savepoints */
    private function statements(callable $run): array
    {
        $seen = [];
        DB::listen(function ($query) use (&$seen) {
            if (preg_match('/^\s*(select|insert|update|delete)\b/i', $query->sql) === 1) {
                $seen[] = strtolower($query->sql);
            }
        });
        $run();

        return $seen;
    }

    private function usedPiece(): int
    {
        Location::create(['code' => 'fn', 'name' => 'Fn', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = $this->product('first-tent');

        return (int) CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3700, 'is_available' => true, 'sort' => 0])->id;
    }

    public function test_the_site_request_queues_on_the_counter_before_it_reads_anything_else(): void
    {
        $piece = $this->usedPiece();

        $sql = $this->statements(fn () => (new PlaceSiteRequest)(['name' => 'А', 'phone' => '+38 (050) 123-45-67'], [], new DeliveryCorrection(DeliveryMethod::Pickup, null, null, null, null), null, null, [$piece]));

        $this->assertStringContainsString('order_number_lock', $sql[0]);
        $this->assertStringContainsString('for update', $sql[0]);
        $this->assertSame(1, Order::count());
    }

    public function test_the_managers_order_does_the_same(): void
    {
        $piece = $this->usedPiece();
        // CreateOrder reads the shop's settings just BEFORE its transaction (outside any, when the manager calls it); warmed, so the list starts at the transaction.
        RentalShopSetting::current();

        $sql = $this->statements(fn () => (new CreateOrder)(null, null, ['name' => 'А', 'phone' => '+38 (050) 123-45-67'], [], OrderStatus::Request, null, OrderChannel::Site, null, null, null, [$piece]));

        $this->assertStringContainsString('order_number_lock', $sql[0]);
        $this->assertStringContainsString('for update', $sql[0]);
    }

    public function test_a_base_without_the_row_is_mended_and_the_number_still_comes(): void
    {
        DB::table('order_number_lock')->delete();

        DB::transaction(function () {
            OrderNumber::holdTheCounter();
            $this->assertSame(1, DB::table('order_number_lock')->count());
            $this->assertSame(OrderNumber::PROVISIONAL_FROM, OrderNumber::nextProvisional());
        });
    }
}
