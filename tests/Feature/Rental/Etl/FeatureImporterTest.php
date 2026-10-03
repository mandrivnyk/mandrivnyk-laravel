<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\FeatureImporter;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductType;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\Rental\FakeLegacyFeatureSource;
use Tests\TestCase;

/**
 * docs/tasks/P-89-features-etl.md. Transformation rules against fixtures; no
 * connection to the real legacy database.
 */
class FeatureImporterTest extends TestCase
{
    use RefreshDatabase;

    private function product(int $legacyId): CatalogueProduct
    {
        $existing = CatalogueProduct::where('legacy_id', $legacyId)->first();
        if ($existing !== null) {
            return $existing;
        }

        $category = CatalogueCategory::create(['sort' => $legacyId, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id, 'slug' => "product-{$legacyId}", 'is_rentable' => true,
            'max_quantity' => 1, 'servicing_days' => 0, 'legacy_id' => $legacyId,
        ]);
    }

    private function variant(int $legacyId, int $productLegacyId): CatalogueProductVariant
    {
        return CatalogueProductVariant::firstOrCreate(['legacy_id' => $legacyId], [
            'catalogue_product_id' => $this->product($productLegacyId)->id,
            'condition' => 'new', 'price' => 1234.5, 'is_available' => true, 'sort' => 0,
        ]);
    }

    /**
     * Type 1 serves: material (varchar, multiple), colour (colour, multiple),
     * weight (dimension.weight), a 2d container "floor" with two components,
     * skirt (boolean), seasons (double). Product 102 has no value for the
     * boolean, i.e. "Не указано".
     */
    private function fixture(): FakeLegacyFeatureSource
    {
        $this->product(100);
        $this->product(101);
        $this->product(102);
        $this->variant(5000, 100);

        return (new FakeLegacyFeatureSource)
            ->addProduct(100, 1)->addProduct(101, 1)->addProduct(102, 1)
            ->addType(1, 'Палатки', 3)
            ->addFeature(10, 'material', 'Материал', 'varchar', selectable: true, multiple: true)
            ->addFeature(11, 'color', 'Цвет', 'color', selectable: true, multiple: true)
            ->addFeature(12, 'ves', 'Вес', 'dimension.weight')
            ->addFeature(14, 'razmer_pola', 'Размер пола', '2d.dimension.length')
            ->addFeature(15, 'razmer_pola.0', 'Размер пола.0', 'dimension.length', parentId: 14)
            ->addFeature(16, 'razmer_pola.1', 'Размер пола.1', 'dimension.length', parentId: 14)
            ->addFeature(17, 'yubka', 'Защитная юбка', 'boolean')
            ->addFeature(18, 'sezon', 'Сезонность', 'double')
            ->addTypeFeature(1, 10, 1)->addTypeFeature(1, 11, 2)->addTypeFeature(1, 12, 3)
            ->addTypeFeature(1, 14, 4)->addTypeFeature(1, 17, 5)->addTypeFeature(1, 18, 6)
            ->addText(10, 1, 'Cordura', 1)->addText(10, 2, 'сталь', 2)
            ->addColour(11, 1, 'черный', 0, 1)->addColour(11, 2, '999985', 0, 2)->addColour(11, 3, '', null, 3)
            ->addDimension(12, 1, 5.6, 'kg', 5.6)->addDimension(12, 2, 1000, 'g', 1.0)->addDimension(12, 3, 1, 'kg', 1.0)
            ->addDimension(15, 1, 2.1, 'm', 2.1)->addDimension(16, 1, 210, 'cm', 2.1)
            ->addNumber(18, 1, 3.0)
            ->addLink(100, 10, 1)->addLink(100, 10, 2)
            ->addLink(100, 11, 1)->addLink(100, 11, 1, skuId: 5000)->addLink(100, 11, 2, skuId: 5000)
            ->addLink(100, 12, 1)->addLink(101, 12, 2)
            ->addLink(100, 15, 1)->addLink(100, 16, 1)
            ->addLink(100, 17, 1)->addLink(101, 17, 0)
            ->addLink(101, 18, 1)
            ->addFeatureUkName(10, 'Матеріал')->addFeatureUkName(11, 'Колір')
            ->addValueUk('varchar', 1, 'Кордура')->addValueUk('color', 1, 'чорний');
    }

    public function test_imports_what_the_legacy_fixture_holds(): void
    {
        $summary = (new FeatureImporter($this->fixture()))->import();

        $this->assertSame(1, $summary->types);
        $this->assertSame(8, $summary->attributes);
        $this->assertSame(1, $summary->containers);
        $this->assertSame(2, $summary->components);
        $this->assertSame(6, $summary->typeAttributeLinks);
        $this->assertSame(1, $summary->typeAttributeLinksOnContainers);
        // 2 text + 3 colour + 3 weight + 1 + 1 components + 1 double + 2 boolean.
        $this->assertSame(13, $summary->options);
        $this->assertSame(12, $summary->values);
        $this->assertSame(3, $summary->productsTyped);

        $this->assertSame(8, CatalogueAttribute::whereNotNull('legacy_id')->count());
        $this->assertSame(13, CatalogueAttributeValueOption::whereNotNull('legacy_id')->count());
        $this->assertSame(12, CatalogueAttributeValue::count());
    }

    public function test_second_run_changes_nothing(): void
    {
        $source = $this->fixture();
        (new FeatureImporter($source))->import();
        $before = $this->counts();

        $summary = (new FeatureImporter($source))->import();

        $this->assertSame($before, $this->counts());
        $this->assertSame(0, $summary->valuesPruned);
        $this->assertSame(12, $summary->values);
    }

    public function test_every_carried_model_has_a_legacy_id(): void
    {
        (new FeatureImporter($this->fixture()))->import();

        $this->assertSame(0, CatalogueProductType::whereNull('legacy_id')->count());
        $this->assertSame(0, CatalogueAttribute::whereNull('legacy_id')->count());
        $this->assertSame(0, CatalogueAttributeValueOption::whereNull('legacy_id')->count());
    }

    /**
     * "Не указано" is the absence of a row and must stay absent: nothing
     * written for product 102, only two options to choose from, and the
     * No row (legacy 0) is a real row, not a missing one.
     */
    public function test_boolean_not_specified_is_not_turned_into_false(): void
    {
        (new FeatureImporter($this->fixture()))->import();

        $skirt = CatalogueAttribute::where('legacy_id', 17)->firstOrFail();
        $this->assertSame(2, $skirt->valueOptions()->count());
        $this->assertSame([0, 1], $skirt->valueOptions()->pluck('legacy_id')->map(fn ($v) => (int) $v)->sort()->values()->all());

        $values = fn (int $productLegacyId) => CatalogueAttributeValue::where('catalogue_attribute_id', $skirt->id)
            ->where('catalogue_product_id', CatalogueProduct::where('legacy_id', $productLegacyId)->value('id'))
            ->with('option')->get();

        $this->assertSame([1], $values(100)->map(fn ($v) => (int) $v->option->legacy_id)->all());
        $this->assertSame([0], $values(101)->map(fn ($v) => (int) $v->option->legacy_id)->all());
        $this->assertCount(0, $values(102));
    }

    public function test_several_values_of_one_attribute_are_kept(): void
    {
        (new FeatureImporter($this->fixture()))->import();

        $material = CatalogueAttribute::where('legacy_id', 10)->firstOrFail();
        $productId = CatalogueProduct::where('legacy_id', 100)->value('id');

        $this->assertSame(2, CatalogueAttributeValue::where('catalogue_attribute_id', $material->id)->where('catalogue_product_id', $productId)->count());
    }

    public function test_a_value_keeps_its_unit_next_to_the_number(): void
    {
        (new FeatureImporter($this->fixture()))->import();

        $weight = CatalogueAttribute::where('legacy_id', 12)->firstOrFail();
        $this->assertSame('kg', $weight->unit);

        $grams = CatalogueAttributeValueOption::where('catalogue_attribute_id', $weight->id)->where('legacy_id', 2)->firstOrFail();
        $this->assertSame('1000 g', $grams->value);
        $this->assertSame('g', $grams->unit);
        $this->assertEqualsWithDelta(1.0, $grams->value_numeric, 1e-12);

        $kilo = CatalogueAttributeValueOption::where('catalogue_attribute_id', $weight->id)->where('legacy_id', 3)->firstOrFail();
        $this->assertSame('1 kg', $kilo->value);
        $this->assertSame('kg', $kilo->unit);
        $this->assertEqualsWithDelta(1.0, $kilo->value_numeric, 1e-12);

        $five = CatalogueAttributeValueOption::where('catalogue_attribute_id', $weight->id)->where('legacy_id', 1)->firstOrFail();
        $this->assertSame('5.6 kg', $five->value);

        // A plain number has no unit and no unit text.
        $double = CatalogueAttributeValueOption::where('legacy_id', 1)->whereHas('attribute', fn ($q) => $q->where('legacy_id', 18))->firstOrFail();
        $this->assertSame('3', $double->value);
        $this->assertNull($double->unit);
        $this->assertEqualsWithDelta(3.0, $double->value_numeric, 1e-12);
    }

    /**
     * P-95: a 2d/3d container is carried as a container. It knows its
     * components, the components stay (numbers, unit, index), and the
     * type -> field link stands on the container, not on the components.
     */
    public function test_container_is_carried_and_knows_its_components(): void
    {
        (new FeatureImporter($this->fixture()))->import();

        $container = CatalogueAttribute::where('legacy_id', 14)->firstOrFail();
        $this->assertSame('2d.dimension.length', $container->value_type->value);
        $this->assertTrue($container->value_type->isContainer());
        $this->assertNull($container->parent_id);
        $this->assertNull($container->component_index);
        $this->assertNull($container->unit);

        $first = CatalogueAttribute::where('legacy_id', 15)->firstOrFail();
        $second = CatalogueAttribute::where('legacy_id', 16)->firstOrFail();
        $this->assertSame('dimension.length', $first->value_type->value);
        $this->assertSame(0, $first->component_index);
        $this->assertSame(1, $second->component_index);
        $this->assertSame('m', $first->unit);
        $this->assertSame($container->id, $first->parent_id);
        $this->assertSame($container->id, $second->parent_id);

        $this->assertSame([15, 16], $container->components()->pluck('legacy_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(0, DB::table('catalogue_type_attribute')->where('catalogue_attribute_id', $first->id)->count());
        $this->assertSame(1, DB::table('catalogue_type_attribute')->where('catalogue_attribute_id', $container->id)->count());

        // The unit stays on the value, not on the container: the components' values keep theirs.
        $cm = CatalogueAttributeValueOption::where('catalogue_attribute_id', $second->id)->firstOrFail();
        $this->assertSame('210 cm', $cm->value);
        $this->assertSame('cm', $cm->unit);
        $this->assertSame(0, CatalogueAttributeValueOption::where('catalogue_attribute_id', $container->id)->count());
    }

    /** The type's form: the container is among its fields and brings its components with it. */
    public function test_type_form_shows_the_measurement_field_with_its_components(): void
    {
        (new FeatureImporter($this->fixture()))->import();

        $type = CatalogueProductType::where('legacy_id', 1)->firstOrFail();
        $fields = $type->attributes()->with('components')->get();

        $container = $fields->firstWhere('legacy_id', 14);
        $this->assertNotNull($container);
        $this->assertSame(['razmer_pola.0', 'razmer_pola.1'], $container->components->pluck('code')->all());
        // Components are not form fields of their own: they hang off the container.
        $this->assertNull($fields->firstWhere('legacy_id', 15));
    }

    public function test_a_container_without_values_is_normal_and_a_component_without_container_stops_the_run(): void
    {
        $summary = (new FeatureImporter($this->fixture()))->import();
        $this->assertSame(0, CatalogueAttributeValue::where('catalogue_attribute_id', CatalogueAttribute::where('legacy_id', 14)->value('id'))->count());
        $this->assertSame(1, $summary->containers);

        $orphan = $this->fixture()->addFeature(30, 'orphan.0', 'Сирота', 'dimension.length', parentId: 777);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not a carried container');
        (new FeatureImporter($orphan))->import();
    }

    public function test_container_is_found_by_legacy_id_not_duplicated_on_rerun(): void
    {
        $source = $this->fixture();
        (new FeatureImporter($source))->import();
        $ids = CatalogueAttribute::whereIn('legacy_id', [14, 15, 16])->orderBy('legacy_id')->pluck('id', 'legacy_id')->all();
        $parents = CatalogueAttribute::whereIn('legacy_id', [15, 16])->pluck('parent_id')->all();

        (new FeatureImporter($source))->import();

        $this->assertSame($ids, CatalogueAttribute::whereIn('legacy_id', [14, 15, 16])->orderBy('legacy_id')->pluck('id', 'legacy_id')->all());
        $this->assertSame($parents, CatalogueAttribute::whereIn('legacy_id', [15, 16])->pluck('parent_id')->all());
    }

    public function test_corrupted_colour_names_are_carried_as_they_are(): void
    {
        (new FeatureImporter($this->fixture()))->import();

        $colour = CatalogueAttribute::where('legacy_id', 11)->firstOrFail();
        $texts = $colour->valueOptions()->pluck('value')->all();

        $this->assertSame(['черный', '999985', ''], $texts);
        $this->assertSame(1, $colour->valueOptions()->whereRaw("value REGEXP '^[0-9]+$'")->count());

        // A blank name keeps its option but gets no translation row at all.
        $blank = $colour->valueOptions()->where('legacy_id', 3)->firstOrFail();
        $this->assertSame(0, $blank->translations()->count());
        $this->assertNull($blank->color_code);
    }

    public function test_ukrainian_exists_only_where_legacy_has_it(): void
    {
        (new FeatureImporter($this->fixture()))->import();

        $uk = fn (int $legacyId) => CatalogueAttribute::where('legacy_id', $legacyId)->firstOrFail()->translations()->where('locale', 'uk')->value('name');

        $this->assertSame('Матеріал', $uk(10));
        $this->assertSame('Колір', $uk(11));
        $this->assertNull($uk(12));
        $this->assertSame(2, DB::table('catalogue_attribute_translations')->where('locale', 'uk')->count());
        $this->assertSame(0, DB::table('catalogue_attribute_translations')->where('locale', 'uk')->where('name', '')->count());

        $this->assertSame(2, DB::table('catalogue_attribute_value_option_translations')->where('locale', 'uk')->count());
        $this->assertSame(0, DB::table('catalogue_attribute_value_option_translations')->where('locale', 'uk')->where('value', '')->count());
        // Types have no Ukrainian in legacy: none created.
        $this->assertSame(0, DB::table('catalogue_product_type_translations')->where('locale', 'uk')->count());
    }

    public function test_a_variant_level_value_sits_next_to_a_product_level_one_of_the_same_pair(): void
    {
        (new FeatureImporter($this->fixture()))->import();

        $colour = CatalogueAttribute::where('legacy_id', 11)->firstOrFail();
        $productId = CatalogueProduct::where('legacy_id', 100)->value('id');
        $rows = CatalogueAttributeValue::where('catalogue_attribute_id', $colour->id)->where('catalogue_product_id', $productId);

        $this->assertSame(3, (clone $rows)->count());
        $this->assertSame(1, (clone $rows)->whereNull('catalogue_product_variant_id')->count());
        $this->assertSame(2, (clone $rows)->whereNotNull('catalogue_product_variant_id')->count());
    }

    public function test_the_type_of_a_product_and_its_fields_are_carried(): void
    {
        (new FeatureImporter($this->fixture()))->import();

        $type = CatalogueProductType::where('legacy_id', 1)->firstOrFail();
        $this->assertSame($type->id, CatalogueProduct::where('legacy_id', 100)->value('catalogue_product_type_id'));
        $this->assertSame([10, 11, 12, 14, 17, 18], $type->attributes()->pluck('legacy_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('Палатки', $type->translations()->where('locale', 'ru')->value('name'));
        $this->assertSame(3, $type->sort);
    }

    /**
     * "Товари, варіанти й ціни не змінилися": the only product column that
     * moves is the type; `updated_at` stays too.
     */
    public function test_products_variants_and_prices_do_not_change(): void
    {
        $source = $this->fixture();
        $snapshot = fn () => [
            DB::table('catalogue_products')->orderBy('id')->get()->map(fn ($r) => collect((array) $r)->except('catalogue_product_type_id')->all())->all(),
            DB::table('catalogue_product_variants')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            (string) DB::table('catalogue_product_variants')->sum('price'),
        ];
        $before = $snapshot();

        (new FeatureImporter($source))->import();
        $this->assertSame($before, $snapshot());

        (new FeatureImporter($source))->import();
        $this->assertSame($before, $snapshot());
    }

    public function test_a_value_legacy_no_longer_has_is_removed_on_rerun(): void
    {
        (new FeatureImporter($this->fixture()))->import();
        $this->assertSame(12, CatalogueAttributeValue::count());

        $smaller = $this->fixture();
        $reflection = new \ReflectionProperty($smaller, 'links');
        $links = $reflection->getValue($smaller);
        array_pop($links);
        $reflection->setValue($smaller, $links);

        $summary = (new FeatureImporter($smaller))->import();

        $this->assertSame(1, $summary->valuesPruned);
        $this->assertSame(11, CatalogueAttributeValue::count());
    }

    public function test_a_missing_product_stops_the_run(): void
    {
        $source = $this->fixture()->addProduct(999, 1)->addLink(999, 10, 1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no catalogue_products row');

        (new FeatureImporter($source))->import();
    }

    public function test_a_missing_variant_stops_the_run(): void
    {
        $source = $this->fixture()->addLink(100, 10, 1, skuId: 424242);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no catalogue_product_variants row');

        (new FeatureImporter($source))->import();
    }

    public function test_an_unknown_value_type_stops_the_run(): void
    {
        $source = $this->fixture()->addFeature(99, 'weird', 'Странная', 'divider');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('maps to no AttributeValueType');

        (new FeatureImporter($source))->import();
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $tables = [
            'catalogue_product_types', 'catalogue_product_type_translations', 'catalogue_attributes',
            'catalogue_attribute_translations', 'catalogue_type_attribute', 'catalogue_attribute_value_options',
            'catalogue_attribute_value_option_translations', 'catalogue_attribute_values',
        ];

        return collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }
}
