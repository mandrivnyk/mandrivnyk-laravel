<?php

namespace Tests\Feature\Orders;

use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Orders\Sale\SaleRefused;
use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;

/**
 * P-483: new goods are a QUANTITY. What is left is derived from the orders (stock minus live sale lines), so an import
 * that rewrites `stock` does not lose what was sold; the last unit goes to one buyer only. The two-process race is in
 * the card's report; here the order of statements is held (the lock comes before the sold count is read) and the
 * sequential refusal is proven, the way P-447 and P-449 hold theirs.
 */
class NewForSaleTest extends TestCase
{
    use RefreshDatabase;

    private function variant(?int $stock, string $condition = 'new', bool $available = true, ?float $price = 5420.0): CatalogueProductVariant
    {
        static $n = 0;
        $n++;
        $product = CatalogueProduct::first() ?? CatalogueProduct::create([
            'catalogue_category_id' => CatalogueCategory::create(['sort' => 1, 'is_active' => true])->id,
            'slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 0, 'is_published' => true, 'legacy_id' => 100,
        ]);

        return CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => $condition, 'article' => "NEW-$n", 'price' => $price,
            'is_available' => $available, 'stock' => $stock, 'sort' => $n, 'legacy_id' => 9000 + $n,
        ]);
    }

    private function sell(CatalogueProductVariant $variant, int $quantity = 1, OrderStatus $status = OrderStatus::Request): Order
    {
        $client = Client::create(['name' => 'Покупець', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => $status, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'catalogue_product_id' => $variant->catalogue_product_id, 'catalogue_product_variant_id' => $variant->id,
            'kind' => OrderItemKind::Sale, 'name_snapshot' => 'x', 'unit_price' => 5420, 'quantity' => $quantity, 'total_price' => 5420 * $quantity,
        ]);

        return $order;
    }

    public function test_the_offer_needs_new_available_priced_and_a_stock_above_zero(): void
    {
        $this->assertTrue(NewForSale::isOffered($this->variant(5)));
        $this->assertFalse(NewForSale::isOffered($this->variant(0)), 'zero is zero');
        $this->assertFalse(NewForSale::isOffered($this->variant(null)), 'NULL (not counted) is no offer of a new one');
        $this->assertFalse(NewForSale::isOffered($this->variant(5, available: false)));
        $this->assertFalse(NewForSale::isOffered($this->variant(5, price: null)));
        $this->assertFalse(NewForSale::isOffered($this->variant(5, condition: 'used')), 'a used piece is UsedForSale\'s');
    }

    public function test_what_is_left_is_stock_minus_live_sale_lines_and_a_returned_order_gives_it_back(): void
    {
        $v = $this->variant(10);
        $this->sell($v, 3);
        $this->sell($v, 2, OrderStatus::Returned);

        $this->assertSame(7, NewForSale::availableOf($v));
        $this->assertSame([$v->id => 3], NewForSale::soldOf([$v->id]));
    }

    public function test_what_is_left_is_never_below_zero(): void
    {
        $v = $this->variant(1);
        $this->sell($v, 4);

        $this->assertSame(0, NewForSale::availableOf($v));
    }

    public function test_the_last_unit_goes_to_one_buyer_only(): void
    {
        $v = $this->variant(1);

        DB::transaction(fn () => NewForSale::lockAndTake([$v->id]));
        $this->sell($v);

        try {
            DB::transaction(fn () => NewForSale::lockAndTake([$v->id]));
            $this->fail('the second buyer got the last unit');
        } catch (SaleRefused $e) {
            $this->assertSame($v->id, $e->variantId);
        }
        $this->assertSame(1, OrderItem::query()->where('catalogue_product_variant_id', $v->id)->count());
    }

    public function test_a_variant_that_is_not_on_offer_is_refused(): void
    {
        $zero = $this->variant(0);

        $this->expectException(SaleRefused::class);
        DB::transaction(fn () => NewForSale::lockAndTake([$zero->id]));
    }

    public function test_the_variants_are_locked_in_id_order_before_the_sold_count_is_read(): void
    {
        $a = $this->variant(5);
        $b = $this->variant(5);
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = strtolower($q->sql);
        });

        DB::transaction(fn () => NewForSale::lockAndTake([$b->id, $a->id]));

        $lock = collect($queries)->search(fn ($s) => str_contains($s, 'catalogue_product_variants') && str_contains($s, 'for update'));
        $sold = collect($queries)->search(fn ($s) => str_contains($s, 'order_items') && str_contains($s, 'for update'));
        $this->assertNotFalse($lock);
        $this->assertNotFalse($sold);
        $this->assertLessThan($sold, $lock, 'lock first, read the sold lines under it');
        $this->assertStringContainsString('order by `id`', $queries[$lock]);
    }

    public function test_the_next_import_does_not_lose_what_was_sold(): void
    {
        $source = new FakeLegacyVariantSource;
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        CatalogueProduct::create(['catalogue_category_id' => $category->id, 'slug' => 'p-100', 'is_rentable' => true, 'servicing_days' => 0, 'legacy_id' => 100]);
        $source->addVariant(id: 1001, productId: 100, name: 'Стан: новий', sku: 'A-1', barcode: null, price: 5420.0, count: 5);
        $source->addSupplier(1, 'own', 'Власний склад', true);
        (new VariantImporter($source))->import();

        $v = CatalogueProductVariant::where('legacy_id', 1001)->firstOrFail();
        $this->sell($v, 2);
        $this->assertSame(3, NewForSale::availableOf($v->fresh()));

        (new VariantImporter($source))->import();

        $this->assertSame(3, NewForSale::availableOf($v->fresh()), 'the import rewrote stock to 5, the sold two still count');
    }
}
