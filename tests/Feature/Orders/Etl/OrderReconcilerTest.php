<?php

namespace Tests\Feature\Orders\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Etl\OrderImporter;
use App\Modules\Orders\Etl\OrderReconciler;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Orders\FakeLegacyOrderSource;
use Tests\TestCase;

/**
 * P-59, "Звірка". The reconciler is only worth something if it can go red:
 * each test breaks one thing in the app (not in the fake) and expects the
 * named line to say MISMATCH. All data is invented.
 */
class OrderReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private FakeLegacyOrderSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        foreach ([[10, 100], [11, 110]] as [$productLegacy, $skuLegacy]) {
            $product = CatalogueProduct::create(['slug' => "p59r-{$productLegacy}", 'max_quantity' => 5, 'servicing_days' => 1, 'legacy_id' => $productLegacy]);
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'is_available' => true, 'sort' => 0, 'legacy_id' => $skuLegacy]);
        }
        foreach ([501, 502] as $contact) {
            $client = Client::create(['name' => "Тестовий {$contact}", 'source_site' => ClientSource::Prokat]);
            ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => $contact]);
        }

        $this->source = (new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '1050.0000', discount: '50.0000', comment: 'Ñandú нотатка')
            ->addRentalItem(1001, 1, 9001, 10, 100, name: 'Ñandú намет', price: '500.0000', deposit: '800.0000')
            ->addRentalItem(1002, 1, 9002, 11, 110, price: '500.0000')
            ->addSaleItem(1003, 1, 10, 100, price: '100.0000')
            ->addOrder(2, 502, total: '300.0000')
            ->addRentalItem(1004, 2, 9003, 10, 100, price: '300.0000', v1: true)
            ->addOrder(3, 501, total: '100.0000')
            ->addSaleItem(1005, 3, 11, 110, price: '100.0000')
            ->addExcluded(4)->addExcluded(5);

        (new OrderImporter($this->source))->import();
    }

    private function report(): array
    {
        $report = (new OrderReconciler($this->source))->run();

        return [$report->ok, implode("\n", $report->lines)];
    }

    private function assertRed(string $label): void
    {
        [$ok, $text] = $this->report();
        $this->assertFalse($ok, 'the report must be red');
        $this->assertMatchesRegularExpression('/\[MISMATCH\] '.preg_quote($label, '/').'/u', $text);
    }

    public function test_it_is_green_after_a_clean_import(): void
    {
        [$ok, $text] = $this->report();

        $this->assertTrue($ok, $text);
        $this->assertStringContainsString('[OK] замовлень без орендних позицій', $text);
        $this->assertStringContainsString('замовлень (COUNT): legacy=3 app=3', $text);
    }

    public function test_it_goes_red_when_an_order_is_missing(): void
    {
        DB::table('order_events')->where('order_id', DB::table('orders')->where('legacy_id', 3)->value('id'))->delete();
        DB::table('order_items')->where('order_id', DB::table('orders')->where('legacy_id', 3)->value('id'))->delete();
        DB::table('orders')->where('legacy_id', 3)->delete();

        $this->assertRed('замовлень (COUNT)');
    }

    public function test_it_goes_red_when_a_sum_drifts(): void
    {
        DB::table('orders')->where('legacy_id', 1)->update(['total_amount' => '1049.0000']);

        $this->assertRed('сума total_amount');
    }

    public function test_it_goes_red_when_an_unknown_deposit_became_zero(): void
    {
        DB::table('rental_bookings')->where('legacy_id', 9002)->update(['deposit_amount' => 0]);

        $this->assertRed('бронювань із заставою рівно 0');
        $this->assertRed('бронювань із невідомою заставою');
    }

    public function test_it_goes_red_when_a_known_deposit_was_dropped_to_null(): void
    {
        DB::table('rental_bookings')->where('legacy_id', 9001)->update(['deposit_amount' => null]);

        $this->assertRed('бронювань із відомою заставою');
    }

    public function test_it_goes_red_when_a_discount_reason_was_invented(): void
    {
        DB::table('orders')->where('legacy_id', 1)->update(['discount_reason' => 'manual']);

        $this->assertRed('замовлень із discount_reason');
    }

    public function test_it_goes_red_when_an_excluded_order_got_in(): void
    {
        DB::table('orders')->where('legacy_id', 3)->update(['legacy_id' => 4]);

        $this->assertRed('виключених, що трапилися в застосунку');
    }

    public function test_it_goes_red_when_an_order_is_not_returned(): void
    {
        DB::table('orders')->where('legacy_id', 1)->update(['status' => 'paid']);

        $this->assertRed('замовлень не в статусі returned');
    }

    public function test_it_goes_red_when_an_event_has_an_actor_or_is_missing(): void
    {
        $orderId = DB::table('orders')->where('legacy_id', 1)->value('id');
        DB::table('order_events')->where('order_id', $orderId)->delete();

        $this->assertRed('замовлень без події створення');
    }

    public function test_it_goes_red_when_the_client_is_wrong(): void
    {
        DB::table('orders')->where('legacy_id', 1)->update(['customer_id' => DB::table('orders')->where('legacy_id', 2)->value('customer_id')]);

        $this->assertRed('замовлень, де клієнт не той');
    }

    public function test_it_tells_n_from_enye_by_bytes(): void
    {
        // The app collation ignores diacritics: 'Nandú' = 'Ñandú' there. LIKE BINARY must not.
        DB::table('order_items')->where('legacy_id', 1001)->update(['name_snapshot' => 'Nandú намет']);

        [$ok, $text] = $this->report();

        $this->assertFalse($ok);
        $this->assertStringContainsString('розбіжність, shop_order_items.id: 1001', $text);
    }

    public function test_it_tells_a_comment_that_lost_its_diacritic(): void
    {
        DB::table('orders')->where('legacy_id', 1)->update(['comment' => 'Nandú нотатка']);

        [$ok, $text] = $this->report();

        $this->assertFalse($ok);
        $this->assertStringContainsString('розбіжність, legacy_id замовлень: 1', $text);
    }

    public function test_it_goes_red_when_a_booking_points_at_another_location(): void
    {
        $other = Location::create(['code' => 'other', 'name' => 'Інша', 'role' => LocationRole::Storage, 'address' => 'Тест', 'is_active' => true]);
        DB::table('rental_bookings')->where('legacy_id', 9001)->update(['pickup_location_id' => $other->id]);

        $this->assertRed('бронювань, де видача чи повернення не на цій локації');
    }

    public function test_the_report_never_prints_a_name_a_comment_or_a_phone(): void
    {
        [, $text] = $this->report();

        foreach (['Ñandú', 'нотатка', 'Тестовий', 'намет'] as $value) {
            $this->assertStringNotContainsString($value, $text);
        }
    }
}
