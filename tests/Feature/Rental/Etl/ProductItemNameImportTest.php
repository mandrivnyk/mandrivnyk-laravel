<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * P-448: the plain name of the item (`item_name`) beside the rental name of the page (`name`). ru from
 * `shop_product.name` - the column the page's rental name is NOT taken from when `prokat_name` is filled; uk from
 * `mylang` `name`, never from `prokat_name`, and never from the ru text (ADR 0009).
 */
class ProductItemNameImportTest extends TestCase
{
    use RefreshDatabase;

    private function product(FakeLegacyCatalogueSource $s, int $id, string $prokatName, string $productName): void
    {
        $s->addProduct(
            productId: $id, prokatId: $id + 800, categoryId: null, url: "p-{$id}",
            enabled: true,
            prokatName: $prokatName, productName: $productName,
            prokatDescription: null, productDescription: null,
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
            maximumQuantity: 1, bufferDays: 0,
            prices: [1 => 10], priceNext: 5,
        );
    }

    private function fixture(): FakeLegacyCatalogueSource
    {
        $s = new FakeLegacyCatalogueSource;

        // 1: both languages carry both names - the real shape (product 187 of legacy).
        $this->product($s, 1, 'Маска детская на прокат Alpine pro Skyfall', ' Маска детская Alpine pro Skyfall ');
        $s->addProductUkText('prokat_name', 1, 'Маска дитяча на прокат Alpine pro Skyfall')
            ->addProductUkText('name', 1, 'Маска дитяча Alpine pro Skyfall');

        // 2: uk has only the page's name - the plain uk name is NULL, not the ru text and not the rental name.
        $this->product($s, 2, 'Аренда чехла Ñ', 'Чехол Ñ');
        $s->addProductUkText('prokat_name', 2, 'Оренда чохла Ñ');

        // 3: no uk at all.
        $this->product($s, 3, 'Прокат N', 'N');

        return $s;
    }

    private function tr(int $legacyId, string $locale): ?CatalogueProductTranslation
    {
        return CatalogueProductTranslation::query()
            ->whereHas('product', fn ($q) => $q->where('legacy_id', $legacyId))
            ->where('locale', $locale)
            ->first();
    }

    public function test_the_item_name_comes_apart_from_the_rental_name_of_the_page(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame('Маска детская на прокат Alpine pro Skyfall', $this->tr(1, 'ru')->name, 'the page keeps its rental name');
        $this->assertSame('Маска детская Alpine pro Skyfall', $this->tr(1, 'ru')->item_name, 'trimmed, 1:1 otherwise');
        $this->assertSame('Маска дитяча на прокат Alpine pro Skyfall', $this->tr(1, 'uk')->name);
        $this->assertSame('Маска дитяча Alpine pro Skyfall', $this->tr(1, 'uk')->item_name);
    }

    public function test_a_language_with_no_plain_name_gets_null_never_a_neighbours_text(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame('Чехол Ñ', $this->tr(2, 'ru')->item_name);
        $this->assertSame('Оренда чохла Ñ', $this->tr(2, 'uk')->name);
        $this->assertNull($this->tr(2, 'uk')->item_name);
        $this->assertNull($this->tr(3, 'uk'));
    }

    public function test_the_item_name_reaches_item_name_in_the_pages_language_then_the_other(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $product = CatalogueProduct::query()->where('legacy_id', 2)->firstOrFail();
        $this->assertSame('Чехол Ñ', $product->itemName('uk'), 'uk has none: production prints the ru one');
        $this->assertSame('Чехол Ñ', $product->itemName('ru'));
        $this->assertSame('Маска дитяча Alpine pro Skyfall', CatalogueProduct::query()->where('legacy_id', 1)->firstOrFail()->itemName('uk'));
    }

    public function test_second_run_changes_nothing(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $before = CatalogueProductTranslation::orderBy('id')->get()->toArray();

        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame($before, CatalogueProductTranslation::orderBy('id')->get()->toArray());
    }

    public function test_a_changed_legacy_name_is_followed_on_the_next_run(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $s = $this->fixture();
        $s->addProductUkText('name', 1, 'Нова назва');

        (new CatalogueImporter($s))->import();

        $this->assertSame('Нова назва', $this->tr(1, 'uk')->item_name);
    }

    public function test_reconciliation_covers_the_item_name_and_fails_on_a_wrong_one(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $clean = (new CatalogueReconciler($this->fixture()))->run();
        $this->assertTrue($clean->ok, implode("\n", $clean->lines));
        $this->assertStringContainsString('item_name, uk', implode("\n", $clean->lines));

        // A binary comparison: the collation of the database treats N and Ñ as equal, the check must not.
        $this->tr(2, 'ru')->update(['item_name' => 'Чехол N']);

        $report = (new CatalogueReconciler($this->fixture()))->run();
        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] item_name, ru', implode("\n", $report->lines));
    }
}
