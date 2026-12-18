<?php

namespace Tests\Feature\Suppliers;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Catalogue\ProductFromSupplierRow;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ViewStockSyncRun;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\SavedPriceFile;
use App\Modules\Suppliers\Sync\PreviewRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;
use ZipArchive;

/**
 * docs/tasks/P-667: a row of a price list that the catalogue does not have, made into a draft product
 * from the run's own screen - and found by the NEXT run, which is the whole point of the card.
 *
 * Every run here is made in the test from a file written in the test; nothing is read from the
 * development database.
 */
class ProductFromUnmatchedRowTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        Storage::fake('local');
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /**
     * The same inline-string xlsx the other suites of this module build (P-534): a sheet of literal
     * cells, so the reading under test is ours and not a library's.
     *
     * @param  list<array<int, string|int|float>>  $rows
     */
    private function priceList(array $rows): string
    {
        $sheet = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $index => $row) {
            $sheet .= '<row r="'.($index + 1).'">';
            foreach ($row as $column => $value) {
                $reference = chr(65 + $column).($index + 1);
                $sheet .= is_string($value)
                    ? '<c r="'.$reference.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_QUOTES, 'UTF-8').'</t></is></c>'
                    : '<c r="'.$reference.'"><v>'.$value.'</v></c>';
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';

        $path = tempnam(sys_get_temp_dir(), 'p667').'.xlsx';
        $this->files[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Прайс" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();

        return $path;
    }

    /** @param  array<string, mixed>  $columns */
    private function supplier(array $columns = []): StockSyncSupplier
    {
        return StockSyncSupplier::create([
            'code' => 'p667', 'name' => 'Команда', 'source_type' => 'upload', 'skip_rows' => 1,
            'column_map' => array_merge([
                'match' => 'barcode', 'match_target' => 'scanbarcode',
                'barcode' => 0, 'name' => 1, 'price' => 2, 'quantity' => 3, 'vendor_code' => 4,
                'quantity_mode' => 'number',
            ], $columns),
            'brands' => ['Команда'], 'zero_missing' => false,
        ]);
    }

    /**
     * A profile whose file holds one position the catalogue has and one it does not.
     *
     * @return array{0: StockSyncSupplier, 1: StockSyncItem}
     */
    private function runWithAnUnmatchedRow(array $columns = []): array
    {
        $supplier = $this->supplier($columns);
        $known = $this->product('known');
        CatalogueProductVariant::create([
            'catalogue_product_id' => $known->id, 'condition' => 'new', 'barcode' => '4743131000002',
            'article' => 'OLD-1', 'price' => 300, 'stock' => 5, 'is_available' => true, 'sort' => 0,
        ]);

        $path = $this->priceList([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок', 'Артикул'],
            ['4743131000002', 'Килимок', 300, 5, 'OLD-1'],
            ['9999999999999', 'Намет Чужий 3', 1500, 7, 'NEW-9'],
        ]);
        SavedPriceFile::put($supplier, $path, 'prices.xlsx');
        PreviewRun::of($supplier);

        $unmatched = StockSyncItem::where('status', StockSyncItemStatus::Unmatched)->firstOrFail();
        $this->assertSame('9999999999999', $unmatched->barcode);

        return [$supplier, $unmatched];
    }

    /** The product made from the unmatched row - found by its words, not by a guess at the slug. */
    private function draft(): CatalogueProduct
    {
        return CatalogueProduct::whereHas('translations', fn ($query) => $query->where('name', 'Намет Чужий 3'))->firstOrFail();
    }

    private function createFrom(StockSyncItem $item, int $categoryId): Testable
    {
        return Livewire::test(ViewStockSyncRun::class, ['record' => $item->stock_sync_run_id])
            ->callTableAction('createProduct', $item, ['categoryId' => $categoryId]);
    }

    public function test_the_row_becomes_a_draft_product_that_the_next_run_matches(): void
    {
        [$supplier, $item] = $this->runWithAnUnmatchedRow();
        $category = $this->category('p667-cat', uk: 'Намети');

        $test = $this->createFrom($item, $category->id);
        $test->assertHasNoTableActionErrors();

        $product = $this->draft();
        $test->assertRedirect(CatalogueProductResource::getUrl('edit', ['record' => $product]));

        // The address is derived from the supplier's own words, transliterated by the framework's rule.
        $this->assertSame(Str::slug('Намет Чужий 3'), $product->slug);

        // The draft itself.
        $this->assertFalse($product->is_published);
        $this->assertTrue($product->is_rentable);
        $this->assertSame($category->id, $product->catalogue_category_id);
        $this->assertSame([$category->id], $product->categories()->pluck('catalogue_categories.id')->all());
        $this->assertSame('Намет Чужий 3', $product->translations()->where('locale', 'uk')->firstOrFail()->name);

        // The variant: new, with the row's identifiers, price and quantity - and it is the main one.
        $variant = $product->variants()->firstOrFail();
        $this->assertSame('new', $variant->condition->value);
        $this->assertSame('9999999999999', $variant->barcode);
        $this->assertSame('NEW-9', $variant->article);
        $this->assertSame('1500.00', $variant->price);
        $this->assertSame(7, $variant->stock);
        $this->assertTrue($variant->is_available);
        $this->assertSame($variant->id, $product->main_variant_id);

        // The point of the card: the same file, read again, now knows this row.
        $before = (int) StockSyncItem::where('status', StockSyncItemStatus::Unmatched)->count();
        PreviewRun::of($supplier);
        $again = StockSyncItem::where('stock_sync_run_id', '>', $item->stock_sync_run_id)
            ->where('match_key', $item->match_key)->firstOrFail();
        $this->assertSame(StockSyncItemStatus::Matched, $again->status);
        $this->assertSame($variant->id, $again->catalogue_product_variant_id);
        $this->assertSame($product->id, $again->catalogue_product_id);
        $this->assertSame(1, $before, 'the first run had exactly one row with nothing in the catalogue');

        // The run's own row is a log of what the file said, and stays as it was.
        $this->assertSame(StockSyncItemStatus::Unmatched, $item->fresh()->status);
        $this->assertNull($item->fresh()->catalogue_product_id);
    }

    public function test_a_profile_matched_by_article_puts_the_key_in_the_article(): void
    {
        [, $item] = $this->runWithAnUnmatchedRow(['match' => 'vendor_code', 'match_target' => 'sku']);
        $category = $this->category('p667-sku');

        $this->assertSame('NEW-9', $item->vendor_code);

        $this->createFrom($item, $category->id)->assertHasNoTableActionErrors();

        $variant = $this->draft()->variants()->firstOrFail();
        $this->assertSame('NEW-9', $variant->article);
        $this->assertSame('9999999999999', $variant->barcode);
    }

    public function test_the_same_row_twice_makes_one_product_and_says_why(): void
    {
        [, $item] = $this->runWithAnUnmatchedRow();
        $category = $this->category('p667-twice');

        $this->createFrom($item, $category->id);
        $this->createFrom($item, $category->id)->assertNotified('Товар не створено');

        $this->assertSame(1, CatalogueProduct::whereHas('translations', fn ($query) => $query->where('name', 'Намет Чужий 3'))->count());
        $this->assertSame(
            'Такий ідентифікатор уже є в каталозі: «Намет Чужий 3». Другий товар із цього рядка не створено.',
            app(ProductFromSupplierRow::class)->blocker($item->fresh()),
        );
    }

    public function test_the_action_is_only_on_a_row_with_nothing_in_the_catalogue(): void
    {
        [, $item] = $this->runWithAnUnmatchedRow();
        $matched = StockSyncItem::where('status', StockSyncItemStatus::Matched)->firstOrFail();

        Livewire::test(ViewStockSyncRun::class, ['record' => $item->stock_sync_run_id])
            ->assertTableActionVisible('createProduct', $item)
            ->assertTableActionHidden('createProduct', $matched);
    }

    public function test_a_row_without_the_identifier_of_its_supplier_is_refused(): void
    {
        [, $item] = $this->runWithAnUnmatchedRow(['match' => 'vendor_code', 'match_target' => 'sku']);
        $item->forceFill(['vendor_code' => '', 'match_key' => ''])->save();

        $this->assertStringContainsString(
            'немає ідентифікатора',
            (string) app(ProductFromSupplierRow::class)->blocker($item->fresh()),
        );
        $this->assertSame(1, CatalogueProduct::count(), 'only the known product of the fixture');
    }

    public function test_the_window_shows_the_row_in_the_suppliers_own_words(): void
    {
        [, $item] = $this->runWithAnUnmatchedRow();

        $this->assertSame(
            'Назва: Намет Чужий 3 · Артикул: NEW-9 · Штрихкод: 9999999999999 · Ціна: 1 500 грн · Залишок: 7',
            ProductFromSupplierRow::summary($item),
        );
    }
}
