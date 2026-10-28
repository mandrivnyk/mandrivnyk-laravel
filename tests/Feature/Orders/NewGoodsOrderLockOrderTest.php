<?php

namespace Tests\Feature\Orders;

use App\Modules\Orders\Actions\DeliveryCorrection;
use App\Modules\Orders\Actions\PlaceSiteRequest;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Sale\SaleRefused;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-483, pass 2: two buyers must not take the last unit. A test in one process cannot make two requests meet, so, as
 * P-449 does for the order number, this one holds the ORDER OF STATEMENTS of a site request that carries a new variant,
 * which is what the guarantee stands on:
 *
 *   1. the number's lock is the first statement (P-449, unchanged);
 *   2. the variants' rows are locked `FOR UPDATE` BEFORE anything reads which of them is new or how much was sold;
 *   3. the sold lines are read with a LOCKING read, never a plain one: a plain read in the transaction is the snapshot
 *      taken before this request waited, and would not see the buyer who committed while it waited.
 *
 * Broken by removing `lockForUpdate()` of the split in CreateOrder (red: 2), by making `soldOf` read plainly (red: 3), and
 * by removing `NewForSale::lockAndTake` from CreateOrder (red: the refusal tests). The six-process run is in the card's report.
 */
class NewGoodsOrderLockOrderTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function newVariant(int $stock = 1, int $price = 5420): int
    {
        Location::firstOrCreate(['code' => 'ng'], ['name' => 'Ng', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = CatalogueProduct::query()->first() ?? $this->product('ng-tent');

        return (int) CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $price, 'is_available' => true, 'stock' => $stock, 'sort' => 1])->id;
    }

    private function place(array $ids): void
    {
        (new PlaceSiteRequest)(['name' => 'А', 'phone' => '+38 (050) 123-45-67'], [], new DeliveryCorrection(DeliveryMethod::Pickup, null, null, null, null), null, null, $ids);
    }

    /** @return list<string> the data statements of $run, in order */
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

    public function test_the_variants_are_locked_before_anything_reads_them_and_the_sold_lines_are_read_under_lock(): void
    {
        $id = $this->newVariant(5);

        $sql = $this->statements(fn () => $this->place([$id]));

        $this->assertStringContainsString('order_number_lock', $sql[0]);
        $this->assertStringContainsString('for update', $sql[0]);

        $firstVariantRead = collect($sql)->search(fn ($s) => str_contains($s, 'from `catalogue_product_variants`'));
        $this->assertNotFalse($firstVariantRead);
        $this->assertStringContainsString('for update', $sql[$firstVariantRead], 'the first read of the variants takes their lock');
        $this->assertStringContainsString('order by `id`', $sql[$firstVariantRead], 'in id order, so two orders never wait on each other crosswise');

        $soldReads = array_values(array_filter($sql, fn ($s) => str_contains($s, 'from `order_items`') && str_contains($s, 'catalogue_product_variant_id')));
        $this->assertNotEmpty($soldReads);
        foreach ($soldReads as $read) {
            $this->assertStringContainsString('for update', $read, 'what is sold is read under lock, never from the snapshot');
        }
        $firstSoldRead = collect($sql)->search(fn ($s) => str_contains($s, 'from `order_items`') && str_contains($s, 'catalogue_product_variant_id'));
        $this->assertLessThan($firstSoldRead, $firstVariantRead, 'lock first, count after');
    }

    public function test_the_last_unit_goes_to_one_request_only_and_the_second_leaves_no_order_behind(): void
    {
        $id = $this->newVariant(1);

        $this->place([$id]);
        $this->assertSame(1, Order::count());

        try {
            $this->place([$id]);
            $this->fail('the second request got the last unit');
        } catch (SaleRefused $e) {
            $this->assertSame($id, $e->variantId);
            $this->assertTrue($e->isNewGoods);
        }
        $this->assertSame(1, Order::count(), 'the refused request left no order');
        $this->assertSame(1, OrderItem::query()->where('catalogue_product_variant_id', $id)->count());
    }

    public function test_a_stock_of_two_goes_to_two_requests_and_not_to_a_third(): void
    {
        $id = $this->newVariant(2);

        $this->place([$id]);
        $this->place([$id]);
        $this->expectException(SaleRefused::class);
        $this->place([$id]);
    }

    public function test_a_refusal_of_the_new_variant_takes_the_used_piece_of_the_same_request_down_with_it(): void
    {
        $new = $this->newVariant(1);
        $used = (int) CatalogueProductVariant::create(['catalogue_product_id' => CatalogueProductVariant::find($new)->catalogue_product_id, 'condition' => 'used', 'price' => 4000, 'is_available' => true, 'sort' => 0])->id;
        $this->place([$new]);

        try {
            $this->place([$used, $new]);
            $this->fail('sold out');
        } catch (SaleRefused) {
        }

        $this->assertSame(1, Order::count());
        $this->assertSame(0, OrderItem::query()->where('catalogue_product_variant_id', $used)->count(), 'the used piece was not kept by a request that failed');
    }
}
