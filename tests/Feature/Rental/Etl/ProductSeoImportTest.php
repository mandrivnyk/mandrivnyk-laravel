<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * docs/tasks/P-96-product-seo-import.md: `meta_title` / `meta_description`
 * of a product reach `seo_title` / `seo_description`, ru from the base
 * columns and uk from `mylang`; nothing is generated or borrowed across locales.
 */
class ProductSeoImportTest extends TestCase
{
    use RefreshDatabase;

    private function product(FakeLegacyCatalogueSource $s, int $id, ?string $metaTitle = null, ?string $metaDescription = null): void
    {
        $s->addProduct(
            productId: $id, prokatId: $id + 800, categoryId: null, url: "p-{$id}",
            enabled: true,
            prokatName: "Назва {$id}", productName: "Назва {$id}",
            prokatDescription: null, productDescription: null,
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
            maximumQuantity: 1, bufferDays: 0,
            prices: [1 => 10], priceNext: 5,
            metaTitle: $metaTitle, metaDescription: $metaDescription,
        );
    }

    private function fixture(): FakeLegacyCatalogueSource
    {
        $s = new FakeLegacyCatalogueSource;

        // 1: SEO in both languages.
        $this->product($s, 1, 'Заголовок Ñ', 'Опис Ñ');
        $s->addProductUkText('prokat_name', 1, 'Назва 1 uk')
            ->addProductUkText('meta_title', 1, 'Заголовок uk')
            ->addProductUkText('meta_description', 1, 'Опис uk');

        // 2: ru only, no uk translation at all.
        $this->product($s, 2, 'Заголовок 2', 'Опис 2');

        // 3: uk SEO without any ru SEO (blank and whitespace in legacy).
        $this->product($s, 3, '', '   ');
        $s->addProductUkText('prokat_name', 3, 'Назва 3 uk')
            ->addProductUkText('meta_title', 3, 'Заголовок 3 uk')
            ->addProductUkText('meta_description', 3, 'Опис 3 uk');

        // 4: no SEO anywhere, but a uk translation exists.
        $this->product($s, 4, null, null);
        $s->addProductUkText('prokat_name', 4, 'Назва 4 uk');

        // 5: uk SEO but no uk name -> no uk row can exist (name is NOT NULL).
        $this->product($s, 5, null, null);
        $s->addProductUkText('meta_title', 5, 'Осиротілий заголовок');

        return $s;
    }

    private function tr(int $legacyId, string $locale): ?CatalogueProductTranslation
    {
        return CatalogueProductTranslation::query()
            ->whereHas('product', fn ($q) => $q->where('legacy_id', $legacyId))
            ->where('locale', $locale)
            ->first();
    }

    public function test_seo_is_carried_in_both_languages(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame(['Заголовок Ñ', 'Опис Ñ'], [$this->tr(1, 'ru')->seo_title, $this->tr(1, 'ru')->seo_description]);
        $this->assertSame(['Заголовок uk', 'Опис uk'], [$this->tr(1, 'uk')->seo_title, $this->tr(1, 'uk')->seo_description]);
        $this->assertSame('Заголовок 2', $this->tr(2, 'ru')->seo_title);
    }

    public function test_missing_uk_translation_creates_no_row(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertNull($this->tr(2, 'uk'));
        $this->assertNull($this->tr(5, 'uk'));
        $this->assertSame(3, CatalogueProductTranslation::where('locale', 'uk')->count());
        $this->assertSame(0, CatalogueProductTranslation::where('locale', 'uk')->where('name', '')->count());
    }

    public function test_uk_seo_without_ru_seo_leaves_ru_empty(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertNull($this->tr(3, 'ru')->seo_title);
        $this->assertNull($this->tr(3, 'ru')->seo_description);
        $this->assertSame('Заголовок 3 uk', $this->tr(3, 'uk')->seo_title);
        $this->assertSame('Опис 3 uk', $this->tr(3, 'uk')->seo_description);
    }

    public function test_empty_stays_empty_and_is_never_generated(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        foreach ([[3, 'ru'], [4, 'ru'], [4, 'uk'], [5, 'ru']] as [$id, $locale]) {
            $this->assertNull($this->tr($id, $locale)->seo_title, "{$id}/{$locale} title");
            $this->assertNull($this->tr($id, $locale)->seo_description, "{$id}/{$locale} description");
        }
    }

    public function test_a_description_longer_than_255_characters_arrives_whole(): void
    {
        $long = str_repeat('Довгий опис. ', 25);
        $s = $this->fixture();
        $s->addProductUkText('meta_description', 4, $long);

        (new CatalogueImporter($s))->import();

        $this->assertSame($long, $this->tr(4, 'uk')->seo_description);
        $this->assertGreaterThan(300, mb_strlen($long));
    }

    public function test_second_run_changes_nothing(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $before = CatalogueProductTranslation::orderBy('id')->get()->toArray();

        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame($before, CatalogueProductTranslation::orderBy('id')->get()->toArray());
    }

    public function test_reconciliation_is_green_and_reports_the_orphan(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $text = implode("\n", $report->lines);
        $this->assertStringContainsString('seo_title, ru', $text);
        $this->assertStringContainsString('seo_title, uk', $text);
        $this->assertStringContainsString('uk meta_title: у легасі 3, поза зоною імпорту 0, без українського імені (не перенесено) 1', $text);
    }

    public function test_reconciliation_fails_on_a_lost_seo_title_and_on_a_diacritic_swap(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $this->tr(2, 'ru')->update(['seo_title' => null]);
        $this->tr(1, 'ru')->update(['seo_description' => 'Опис N']);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $text = implode("\n", $report->lines);
        $this->assertStringContainsString('[MISMATCH] seo_title, ru', $text);
        $this->assertStringContainsString('[MISMATCH] seo_description, ru', $text);
    }

    public function test_reconciliation_fails_when_seo_was_invented(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $this->tr(4, 'ru')->update(['seo_title' => 'Вигадано']);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] seo_title, ru', implode("\n", $report->lines));
    }
}
