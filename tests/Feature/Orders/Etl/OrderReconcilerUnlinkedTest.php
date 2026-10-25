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
 * P-59: the count of items without a catalogue counterpart is expected from
 * legacy plus OUR catalogue tables, never from the nulls the importer wrote.
 * Each test breaks the app side (not the fake) and expects red. Invented data.
 */
class OrderReconcilerUnlinkedTest extends TestCase
{
    use RefreshDatabase;

    private FakeLegacyOrderSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'p59u-10', 'servicing_days' => 1, 'legacy_id' => 10]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'is_available' => true, 'sort' => 0, 'legacy_id' => 100]);
        $client = Client::create(['name' => 'Тестовий', 'source_site' => ClientSource::Prokat]);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => 501]);

        $this->source = (new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '700.0000')
            ->addRentalItem(1001, 1, 9001, 10, 100, price: '500.0000')
            ->addRentalItem(1002, 1, 9002, 10, 999, price: '100.0000')   // sku gone everywhere
            ->addSaleItem(1003, 1, 77, 101, price: '100.0000')           // product not ours, sku known to legacy but not to us
            ->legacyHasSkus([100, 101]);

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
        $this->assertFalse($ok);
        $this->assertMatchesRegularExpression('/\[MISMATCH\] '.preg_quote($label, '/').'/u', $text);
    }

    public function test_it_names_the_unlinked_items_and_is_green(): void
    {
        [$ok, $text] = $this->report();

        $this->assertTrue($ok, $text);
        $this->assertStringContainsString('[OK] позицій без відповідника в каталозі (з легасі: sku_id чи товару в нашому каталозі немає): legacy=2 app=2', $text);
        $this->assertStringContainsString('[OK]   з них орендних: legacy=1 app=1', $text);
    }

    public function test_it_goes_red_when_an_unlinked_item_was_silently_linked(): void
    {
        DB::table('order_items')->where('legacy_id', 1002)->update([
            'catalogue_product_id' => CatalogueProduct::where('legacy_id', 10)->value('id'),
            'catalogue_product_variant_id' => CatalogueProductVariant::where('legacy_id', 100)->value('id'),
        ]);

        $this->assertRed('позицій без відповідника в каталозі');
    }

    public function test_it_goes_red_when_a_linked_item_lost_its_keys(): void
    {
        DB::table('order_items')->where('legacy_id', 1001)->update(['catalogue_product_id' => null, 'catalogue_product_variant_id' => null]);

        $this->assertRed('позицій без відповідника в каталозі');
    }

    public function test_it_goes_red_when_only_one_key_is_empty(): void
    {
        DB::table('order_items')->where('legacy_id', 1003)->update(['catalogue_product_variant_id' => CatalogueProductVariant::where('legacy_id', 100)->value('id')]);

        $this->assertRed('позицій, де порожній лише один із двох ключів');
    }

    public function test_it_goes_red_when_the_booking_of_an_unlinked_item_kept_a_product(): void
    {
        DB::table('rental_bookings')->where('legacy_id', 9002)->update(['catalogue_product_id' => CatalogueProduct::where('legacy_id', 10)->value('id')]);

        $this->assertRed('бронювань без товару');
    }

    public function test_it_goes_red_when_a_sku_absent_from_legacy_itself_is_linked(): void
    {
        // legacy says sku 100 is gone too; the app still links item 1001 to it.
        $this->source->legacyHasSkus([]);

        $this->assertRed('позицій, чий sku_id немає й у самому легасі, але ключ у нас не порожній');
    }

    /**
     * Losing a name legacy did keep is still a divergence: the line then has
     * no trace at all, and we made that happen.
     */
    public function test_it_goes_red_when_a_name_legacy_had_is_lost(): void
    {
        DB::table('order_items')->where('legacy_id', 1002)->update(['name_snapshot' => '']);

        $this->assertRed('позицій без сліду взагалі');
    }

    /**
     * Owner's call of 2026-10-02: when legacy itself stored no name, the line
     * has no trace and nobody can give it one. That is counted and named, not
     * failed — otherwise the check is red forever on a fact of 2020 and stops
     * being a signal (P-29). Mirrors the test above: same empty name, but here
     * legacy is empty too.
     */
    public function test_it_stays_green_when_legacy_never_had_the_name_either(): void
    {
        $this->source->changeItem(1002, 'name', '');
        DB::table('order_items')->where('legacy_id', 1002)->update(['name_snapshot' => '']);

        [$ok, $text] = $this->report();

        $this->assertTrue($ok, $text);
        $this->assertStringContainsString('позицій без сліду взагалі', $text);
    }

    /**
     * P-472: the SKU is believed over a `product_id` we do not have. The
     * reconciler reads the same rule as the importer, so this line is
     * EXPECTED linked, and an importer that left it empty goes red.
     */
    public function test_a_line_whose_product_is_not_ours_but_whose_sku_is_is_expected_linked(): void
    {
        $this->source->addSaleItem(1004, 1, 77, 100, price: '100.0000');
        (new OrderImporter($this->source))->import();

        [$ok, $text] = $this->report();
        $this->assertTrue($ok, $text);
        $this->assertNotNull(DB::table('order_items')->where('legacy_id', 1004)->value('catalogue_product_variant_id'));

        DB::table('order_items')->where('legacy_id', 1004)->update(['catalogue_product_id' => null, 'catalogue_product_variant_id' => null]);
        $this->assertRed('позицій без відповідника в каталозі');
    }
}
