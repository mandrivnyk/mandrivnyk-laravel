<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\FeatureImporter;
use App\Modules\Rental\Etl\FeatureReconciler;
use App\Modules\Rental\Etl\ReconciliationReport;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rental\FakeLegacyFeatureSource;
use Tests\TestCase;

/**
 * docs/tasks/P-89-features-etl.md, "Готово, коли": the reconciliation must
 * know how to disagree, and its expectations come from legacy.
 */
class FeatureReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private function product(int $legacyId): void
    {
        $category = CatalogueCategory::create(['sort' => $legacyId, 'is_active' => true]);
        CatalogueProduct::create([
            'catalogue_category_id' => $category->id, 'slug' => "product-{$legacyId}", 'is_rentable' => true,
            'max_quantity' => 1, 'servicing_days' => 0, 'legacy_id' => $legacyId,
        ]);
    }

    private function fixture(): FakeLegacyFeatureSource
    {
        $this->product(100);
        $this->product(101);
        $this->product(102);

        return (new FakeLegacyFeatureSource)
            ->addProduct(100, 1)->addProduct(101, 1)->addProduct(102, 1)
            ->addType(1, 'Палатки', 3)
            ->addFeature(10, 'material', 'Ñandu', 'varchar', selectable: true, multiple: true)
            ->addFeature(11, 'color', 'Цвет', 'color', selectable: true, multiple: true)
            ->addFeature(12, 'ves', 'Вес', 'dimension.weight')
            ->addFeature(14, 'razmer_pola', 'Размер пола', '2d.dimension.length')
            ->addFeature(15, 'razmer_pola.0', 'Размер пола.0', 'dimension.length', parentId: 14)
            ->addFeature(17, 'yubka', 'Защитная юбка', 'boolean')
            ->addTypeFeature(1, 10, 1)->addTypeFeature(1, 11, 2)->addTypeFeature(1, 12, 3)
            ->addTypeFeature(1, 14, 4)->addTypeFeature(1, 17, 5)
            ->addText(10, 1, 'Cordura')->addText(10, 2, 'сталь')
            ->addColour(11, 1, 'черный', 0)->addColour(11, 2, '999985', 0)
            ->addDimension(12, 1, 5.6, 'kg', 5.6)->addDimension(12, 2, 1000, 'g', 1.0)
            ->addDimension(15, 1, 2.1, 'm', 2.1)
            ->addLink(100, 10, 1)->addLink(100, 10, 2)->addLink(100, 11, 1)
            ->addLink(100, 12, 1)->addLink(101, 12, 2)->addLink(100, 15, 1)
            ->addLink(100, 17, 1)->addLink(101, 17, 0)
            ->addFeatureUkName(10, 'Матеріал')->addValueUk('varchar', 1, 'Кордура');
    }

    private function imported(): FakeLegacyFeatureSource
    {
        $source = $this->fixture();
        (new FeatureImporter($source))->import();

        return $source;
    }

    private function report(FakeLegacyFeatureSource $source): ReconciliationReport
    {
        return (new FeatureReconciler($source))->run();
    }

    private function mismatches(ReconciliationReport $report): array
    {
        return array_values(array_filter($report->lines, fn ($l) => str_starts_with($l, '[MISMATCH]')));
    }

    public function test_it_matches_after_a_faithful_import(): void
    {
        $report = $this->report($this->imported());

        $this->assertSame([], $this->mismatches($report), implode("\n", $report->lines));
        $this->assertTrue($report->ok);
        $this->assertStringContainsString('стан: Да=1, Нет=1, Не указано=1 (разом пар 3)', implode("\n", $report->lines));
    }

    public function test_it_mismatches_before_anything_is_imported(): void
    {
        $this->assertFalse($this->report($this->fixture())->ok);
    }

    /** `Ñ` and `N` are equal under the legacy collation; the binary check is what tells them apart. */
    public function test_it_sees_a_diacritic_that_the_collation_would_forgive(): void
    {
        $source = $this->imported();

        DB::table('catalogue_attribute_translations')->where('locale', 'ru')->where('name', 'Ñandu')->update(['name' => 'Nandu']);

        $report = $this->report($source);

        $this->assertFalse($report->ok);
        $this->assertContains(
            '[MISMATCH] catalogue_attribute_translations.name (ru): значень збігається (LIKE BINARY): legacy=6 app=5',
            $this->mismatches($report),
        );
    }

    public function test_it_sees_a_missing_value_row(): void
    {
        $source = $this->imported();
        CatalogueAttributeValue::query()->orderBy('id')->firstOrFail()->delete();

        $this->assertFalse($this->report($source)->ok);
    }

    public function test_it_sees_not_specified_turned_into_false(): void
    {
        $source = $this->imported();

        $skirt = CatalogueAttribute::where('legacy_id', 17)->firstOrFail();
        CatalogueAttributeValue::create([
            'catalogue_product_id' => CatalogueProduct::where('legacy_id', 102)->value('id'),
            'catalogue_attribute_id' => $skirt->id,
            'catalogue_attribute_value_option_id' => $skirt->valueOptions()->where('legacy_id', 0)->value('id'),
            'sort' => 0,
        ]);

        $report = $this->report($source);

        $this->assertFalse($report->ok);
        $this->assertContains('[MISMATCH] boolean: Нет (0) — рядків: legacy=1 app=2', $this->mismatches($report));
        $this->assertContains('[MISMATCH] boolean: Не указано — пар без жодного рядка значення: legacy=1 app=0', $this->mismatches($report));
    }

    public function test_it_sees_a_unit_lost_from_a_value(): void
    {
        $source = $this->imported();
        CatalogueAttributeValueOption::where('legacy_id', 2)->whereHas('attribute', fn ($q) => $q->where('legacy_id', 12))
            ->update(['unit' => null, 'value' => '1000']);

        $this->assertFalse($this->report($source)->ok);
    }

    public function test_it_sees_a_swapped_value(): void
    {
        $source = $this->imported();

        // Same counts, wrong option: product 100 gets weight option 2 instead of 1.
        $weight = CatalogueAttribute::where('legacy_id', 12)->firstOrFail();
        $row = CatalogueAttributeValue::where('catalogue_attribute_id', $weight->id)
            ->where('catalogue_product_id', CatalogueProduct::where('legacy_id', 100)->value('id'))->firstOrFail();
        $row->catalogue_attribute_value_option_id = $weight->valueOptions()->where('legacy_id', 2)->value('id');
        $row->save();

        $report = $this->report($source);
        $this->assertFalse($report->ok);
        $this->assertContains('[MISMATCH] catalogue_attribute_values: набір (товар|sku|характеристика|значення): відсутніх у нас: legacy=0 app=1', $this->mismatches($report));
    }

    public function test_it_names_the_containers_and_the_corrupted_colours(): void
    {
        $text = implode("\n", $this->report($this->imported())->lines);

        $this->assertStringContainsString('контейнерів без власних значень: 1 (legacy_id: 14) — так і має бути', $text);
        $this->assertStringNotContainsString('не перенесено', $text);
        $this->assertStringContainsString('[OK] catalogue_type_attribute: з них на 2d/3d-контейнері (COUNT): legacy=1 app=1', $text);
        $this->assertStringContainsString('[OK] назви кольорів, що складаються лише з цифр: legacy=1 app=1', $text);
    }

    /** A container has zero values by nature; the check must not call that a defect. */
    public function test_a_container_without_values_does_not_redden_the_check(): void
    {
        $source = $this->imported();
        $container = CatalogueAttribute::where('legacy_id', 14)->firstOrFail();
        $this->assertSame(0, CatalogueAttributeValue::where('catalogue_attribute_id', $container->id)->count());

        $report = $this->report($source);

        $this->assertSame([], $this->mismatches($report));
        $this->assertTrue($report->ok);
        $this->assertContains('[OK] контейнерів (COUNT): legacy=1 app=1', $report->lines);
        $this->assertContains('[OK] компонентів, що лишилися на місці (COUNT): legacy=1 app=1', $report->lines);
    }

    public function test_it_sees_a_component_cut_off_from_its_container(): void
    {
        $source = $this->imported();
        CatalogueAttribute::where('legacy_id', 15)->update(['parent_id' => null]);

        $report = $this->report($source);

        $this->assertFalse($report->ok);
        $this->assertContains('[MISMATCH] компонентів із контейнером (parent_id не NULL) (COUNT): legacy=1 app=0', $this->mismatches($report));
    }

    public function test_it_sees_a_type_link_to_the_container_lost(): void
    {
        $source = $this->imported();
        DB::table('catalogue_type_attribute')->where('catalogue_attribute_id', CatalogueAttribute::where('legacy_id', 14)->value('id'))->delete();

        $report = $this->report($source);

        $this->assertFalse($report->ok);
        $this->assertContains('[MISMATCH] catalogue_type_attribute (COUNT): legacy=5 app=4', $this->mismatches($report));
    }
}
