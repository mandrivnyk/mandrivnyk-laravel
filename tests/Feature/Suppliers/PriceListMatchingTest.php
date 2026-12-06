<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Enums\StockSyncMatchTarget;
use App\Modules\Suppliers\Enums\StockSyncQuantity;
use App\Modules\Suppliers\Matching\PriceListMatcher;
use App\Modules\Suppliers\Matching\UsedPrice;
use App\Modules\Suppliers\Matching\VariantIndex;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\ColumnMap;
use App\Modules\Suppliers\PriceList\PriceProfile;
use App\Modules\Suppliers\PriceList\PriceRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-488, docs/tasks/P-488-matching-a-price-row-to-our-variant.md. The two axes, separately; the three
 * quantity modes; the derived price of a used variant; and the one thing this card must never do -
 * guess. Nothing here writes to the catalogue, and a test measures that.
 */
class PriceListMatchingTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function variant(CatalogueProduct $product, string $condition = 'new', ?string $barcode = null, ?string $article = null, float $price = 1000): CatalogueProductVariant
    {
        return CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => $condition,
            'barcode' => $barcode,
            'article' => $article,
            'price' => $price,
            'is_available' => true,
            'sort' => 0,
        ]);
    }

    /** @param  array<string, mixed>  $map */
    private function items(array $rows, array $map, int $defaultQuantity = 0): array
    {
        return PriceRows::of($rows, PriceProfile::fromArray(['column_map' => $map, 'default_quantity' => $defaultQuantity]));
    }

    public function test_the_barcode_axis_matches_our_barcode_and_the_article_axis_our_article(): void
    {
        $product = $this->product('tent');
        $byBarcode = $this->variant($product, barcode: '4743131038288', article: 'TE-1');
        $byArticle = $this->variant($product, barcode: null, article: 'TE-A028');

        // Axis 1 of the profile: the price list's barcode column. Axis 2: our `barcode`.
        $items = $this->items([['4743131038288', 2500]], ['match' => 'barcode', 'barcode' => 0, 'price' => 1]);
        $result = (new VariantIndex(StockSyncMatchTarget::ScanBarcode))->match($items[0]['match_key']);
        $this->assertSame(StockSyncItemStatus::Matched, $result->status);
        $this->assertSame($byBarcode->id, $result->variantId);

        // Axis 1: the vendor code column. Axis 2: our `article`. The spelling of the key does not matter.
        $items = $this->items([['te-a 028', 3650]], ['match' => 'vendor_code', 'vendor_code' => 0, 'price' => 1]);
        $result = (new VariantIndex(StockSyncMatchTarget::Sku))->match($items[0]['match_key']);
        $this->assertSame($byArticle->id, $result->variantId, 'the key is compared normalized: «te-a 028» is «TE-A028»');
    }

    /**
     * A finding of this card, not a defect of it: `MatchKey` upper-cases the key and drops spaces and
     * dashes, but it cannot see that a Cyrillic «А» is not a Latin «A». Travel Extreme's real price
     * list carries BOTH spellings - «ТE-А0152» with Cyrillic letters beside «TE05235» in Latin - so
     * such a row stays unmatched. Folding the lookalikes would be guessing, which this card forbids,
     * and it is written down here so the next person measures it instead of discovering it.
     */
    public function test_a_cyrillic_lookalike_is_not_the_same_key_and_stays_unmatched(): void
    {
        $this->variant($this->product('tent'), barcode: null, article: 'TE-A0152');

        $cyrillic = $this->items([['ТE-А0152', 85]], ['match' => 'vendor_code', 'vendor_code' => 0, 'price' => 1]);
        $latin = $this->items([['TE-A0152', 85]], ['match' => 'vendor_code', 'vendor_code' => 0, 'price' => 1]);
        $index = new VariantIndex(StockSyncMatchTarget::Sku);

        $this->assertSame(StockSyncItemStatus::Unmatched, $index->match($cyrillic[0]['match_key'])->status);
        $this->assertSame(StockSyncItemStatus::Matched, $index->match($latin[0]['match_key'])->status);
    }

    public function test_the_axes_are_never_mixed(): void
    {
        $product = $this->product('tent');
        $this->variant($product, barcode: '4743131038288', article: 'TE-А028');

        $article = $this->items([['TE-А028', 100]], ['match' => 'vendor_code', 'vendor_code' => 0, 'price' => 1]);
        $barcode = $this->items([['4743131038288', 100]], ['match' => 'barcode', 'barcode' => 0, 'price' => 1]);

        // An article compared with our barcode column finds nothing, and that is the point: the two
        // axes are the profile's, and «схоже» is not a reason to cross them.
        $this->assertSame(StockSyncItemStatus::Unmatched, (new VariantIndex(StockSyncMatchTarget::ScanBarcode))->match($article[0]['match_key'])->status);
        $this->assertSame(StockSyncItemStatus::Unmatched, (new VariantIndex(StockSyncMatchTarget::Sku))->match($barcode[0]['match_key'])->status);
    }

    public function test_two_variants_with_one_key_are_ambiguous_and_name_nothing(): void
    {
        $product = $this->product('tent');
        $this->variant($product, barcode: '4743131038288');
        $this->variant($this->product('other'), barcode: '4743131038288');

        $result = (new VariantIndex)->match('4743131038288');

        $this->assertSame(StockSyncItemStatus::Ambiguous, $result->status);
        $this->assertSame(2, $result->candidates, 'the report says how many, so a person can settle it');
        $this->assertNull($result->variantId, 'and no variant is named: guessing here costs the catalogue');
        $this->assertFalse($result->matched());
    }

    public function test_an_empty_key_and_an_unknown_key_are_unmatched_not_errors(): void
    {
        $this->variant($this->product('tent'), barcode: '4743131038288');
        $index = new VariantIndex;

        $this->assertSame(StockSyncItemStatus::Unmatched, $index->match('')->status);
        $this->assertSame(StockSyncItemStatus::Unmatched, $index->match('0000000000000')->status);
        $this->assertSame(1, $index->size(), 'one key in the catalogue');
    }

    public function test_a_cell_with_several_barcodes_gives_several_keys(): void
    {
        $product = $this->product('tent');
        $variant = $this->variant($product, barcode: "4743131038288\n4743131038289, 4743131038290;4743131038291");

        $index = new VariantIndex;
        foreach (['4743131038288', '4743131038289', '4743131038290', '4743131038291'] as $key) {
            $this->assertSame($variant->id, $index->match($key)->variantId, 'the old multi-line barcode field: '.$key);
        }
        $this->assertSame(4, $index->size());
    }

    public function test_used_variants_stay_out_of_the_index_and_are_found_by_product(): void
    {
        $product = $this->product('tent');
        $new = $this->variant($product, barcode: '4743131038288', price: 1500);
        // A used variant with the SAME barcode: the legacy had to recognise «б/в» in a name, our
        // schema says condition = used, and either way it never competes for the key.
        $used = $this->variant($product, condition: 'used', barcode: '4743131038288', price: 1100);

        $index = new VariantIndex;
        $result = $index->match('4743131038288');

        $this->assertSame(StockSyncItemStatus::Matched, $result->status, 'the used twin does not make this ambiguous');
        $this->assertSame($new->id, $result->variantId);
        $this->assertSame([$used->id], array_column($index->usedOf($product->id), 'id'));
        $this->assertSame([], $index->usedOf($this->product('other')->id));
    }

    public function test_the_used_price_is_derived_from_the_new_one(): void
    {
        $this->assertSame(1100.0, UsedPrice::of(1500), 'the card s own example: 1500 -> 1050 -> 1100');
        $this->assertSame(700.0, UsedPrice::of(1000));
        $this->assertSame(700.0, UsedPrice::of(999), '699.3 rounds UP to 700');
        $this->assertSame(100.0, UsedPrice::of(100), '70 rounds up to 100, never down to nothing');
        $this->assertSame(0.0, UsedPrice::of(0), 'no new price, no used price - not a floor of 100');

        $supplier = StockSyncSupplier::create(['code' => 'elan', 'used_multiplier' => 0.5, 'used_round' => 50]);
        $this->assertSame(750.0, UsedPrice::ofSupplier(1500, $supplier), "the profile's own numbers, not ours");
    }

    public function test_the_three_quantity_modes_each_have_their_case(): void
    {
        // number: the figure in the column.
        $number = $this->items([['4743131038288', 2500, '7']], ['match' => 'barcode', 'barcode' => 0, 'price' => 1, 'quantity' => 2, 'quantity_mode' => 'number']);
        $this->assertSame(7, $number[0]['quantity']);

        // flag: any non-empty character means «there is», and the figure comes from the profile.
        $flag = $this->items([['4743131038288', 2500, 'є'], ['4743131038289', 300, '']], ['match' => 'barcode', 'barcode' => 0, 'price' => 1, 'quantity' => 2, 'quantity_mode' => 'flag'], defaultQuantity: 50);
        $this->assertSame([50, 0], array_column($flag, 'quantity'));

        // constant: there is no column at all, so everyone gets the same figure.
        $constant = $this->items([['4743131038288', 2500]], ['match' => 'barcode', 'barcode' => 0, 'price' => 1, 'quantity_mode' => 'constant'], defaultQuantity: 3);
        $this->assertSame(3, $constant[0]['quantity']);

        // marker (P-661): WHICH phrase. The second phrase is as non-empty as the first and means nought.
        $marker = $this->items([
            ['4743131038288', 2500, 'В наявності'],
            ['4743131038289', 300, 'Немає в наявності'],
            ['4743131038290', 400, ''],
        ], ['match' => 'barcode', 'barcode' => 0, 'price' => 1, 'quantity' => 2, 'quantity_mode' => 'marker',
            'stock_markers' => 'В наявності'], defaultQuantity: 7);
        $this->assertSame([7, 0, 0], array_column($marker, 'quantity'), 'the flag mode reads all three as «є»');
    }

    /**
     * P-661, what the phrase mode promises beyond the line above: the comparison is folded (case, the
     * edges, and the no-break space Excel hands out), several phrases may be named at once, and a mode
     * with NO phrase named is not «everything is nought» - it is the flag mode, because a file read as
     * all-nought zeroes a supplier's whole range in one run.
     */
    public function test_the_phrase_mode_folds_the_comparison_and_refuses_to_zero_a_file_on_nothing(): void
    {
        $map = ['match' => 'barcode', 'barcode' => 0, 'price' => 1, 'quantity' => 2, 'quantity_mode' => 'marker'];
        $rows = [
            ['4743131038288', 2500, '  в НАЯВНОСТІ '],
            ['4743131038289', 300, "В\xc2\xa0наявності"],
            ['4743131038290', 400, 'Під замовлення'],
            ['4743131038291', 500, 'Є на складі'],
        ];

        $folded = $this->items($rows, $map + ['stock_markers' => "В наявності\nЄ на складі"], defaultQuantity: 4);
        $this->assertSame([4, 4, 0, 4], array_column($folded, 'quantity'),
            'case, the edges and a no-break space are not a different phrase; two markers are two');

        $commas = $this->items($rows, $map + ['stock_markers' => 'В наявності, Є на складі'], defaultQuantity: 4);
        $this->assertSame([4, 4, 0, 4], array_column($commas, 'quantity'), 'a comma separates as a line does');

        $nothing = $this->items($rows, $map + ['stock_markers' => '   '], defaultQuantity: 4);
        $this->assertSame([4, 4, 4, 4], array_column($nothing, 'quantity'),
            'no phrase named: the flag mode, not a file read as nought');
        $this->assertSame(StockSyncQuantity::Flag,
            ColumnMap::of($map + ['stock_markers' => ''])->quantityMode,
            'and the profile says so when asked, rather than keeping a mode it cannot carry out');
    }

    public function test_a_matched_list_says_what_became_of_every_row_and_writes_nothing(): void
    {
        $product = $this->product('tent');
        $new = $this->variant($product, barcode: '4743131038288', price: 2000);
        $used = $this->variant($product, condition: 'used', barcode: null, price: 1400);
        $this->variant($this->product('twin-a'), barcode: '4743131038289');
        $this->variant($this->product('twin-b'), barcode: '4743131038289');

        $before = [CatalogueProductVariant::count(), DB::table('catalogue_product_variants')->orderBy('id')->pluck('price')->all()];

        $items = $this->items([
            ['4743131038288', 2500, '3'],   // matched
            ['4743131038289', 300, '1'],    // ambiguous: two variants carry that key
            ['9999999999999', 100, '5'],    // unmatched: nobody carries it
            ['', 100, '5'],                 // no key at all: not even a row
        ], ['match' => 'barcode', 'barcode' => 0, 'price' => 1, 'quantity' => 2, 'quantity_mode' => 'number']);
        $index = new VariantIndex;
        $rows = PriceListMatcher::of($items, $index);

        $this->assertSame(['matched', 'ambiguous', 'unmatched'], array_column($rows, 'status'), 'a row without a key never became a row');
        $this->assertSame($new->id, $rows[0]['variant_id']);
        $this->assertSame([$used->id], $rows[0]['used'], 'the used twin of the matched product travels with the row');
        $this->assertSame(2, $rows[1]['candidates']);
        $this->assertSame([], $rows[2]['used']);
        $this->assertSame(
            ['rows' => 3, 'matched' => 1, 'unmatched' => 1, 'ambiguous' => 1, 'keys_in_catalogue' => 2],
            PriceListMatcher::summary($rows, $index),
        );

        $this->assertSame($before, [CatalogueProductVariant::count(), DB::table('catalogue_product_variants')->orderBy('id')->pluck('price')->all()],
            'neither a variant nor a price moved: writing is P-490');
    }

    public function test_the_index_is_built_once_and_can_be_told_to_forget(): void
    {
        $product = $this->product('tent');
        $this->variant($product, barcode: '4743131038288');
        $index = new VariantIndex;
        $this->assertSame(1, $index->size());

        $this->variant($product, barcode: '4743131038289');
        $this->assertSame(1, $index->size(), 'the index is a snapshot, which is why an import has to reset it');

        $index->reset();
        $this->assertSame(2, $index->size());
    }
}
