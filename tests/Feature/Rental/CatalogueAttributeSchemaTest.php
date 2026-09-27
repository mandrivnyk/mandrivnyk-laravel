<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductType;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Structural coverage for docs/tasks/P-31-attribute-schema.md and
 * docs/decisions/0022-product-attributes.md, in the shape of
 * `tests/Feature/Rental/SchemaTest.php` (P-02) and its P-23 additions: no
 * business logic, no ETL — only shape (nullability, unique keys, real
 * foreign keys with their `ON DELETE` rules read from `information_schema`,
 * and that the object graph the card describes can be persisted).
 */
class CatalogueAttributeSchemaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array<string, mixed>>
     */
    private function columns(string $table): array
    {
        $columns = [];

        foreach (Schema::getColumns($table) as $column) {
            $columns[$column['name']] = $column;
        }

        return $columns;
    }

    private function deleteRule(string $table, string $constraint): ?string
    {
        $row = DB::selectOne(
            'select DELETE_RULE from information_schema.REFERENTIAL_CONSTRAINTS '.
            'where CONSTRAINT_SCHEMA = DATABASE() and TABLE_NAME = ? and CONSTRAINT_NAME = ?',
            [$table, $constraint]
        );

        return $row?->DELETE_RULE;
    }

    private function assertUniqueIndexOn(string $table, array $columns): void
    {
        $found = collect(Schema::getIndexes($table))
            ->first(fn (array $index) => $index['unique'] && $index['columns'] === $columns);

        $this->assertNotNull($found, 'Expected a unique index on '.$table.' ('.implode(', ', $columns).')');
    }

    public function test_nullable_columns_match_the_document(): void
    {
        $cases = [
            ['catalogue_product_types', 'icon'],
            ['catalogue_product_types', 'legacy_id'],
            ['catalogue_products', 'catalogue_product_type_id'],
            ['catalogue_attributes', 'unit'],
            ['catalogue_attributes', 'parent_id'],
            ['catalogue_attributes', 'component_index'],
            ['catalogue_attributes', 'legacy_id'],
            ['catalogue_attribute_value_options', 'value_numeric'],
            ['catalogue_attribute_value_options', 'unit'],
            ['catalogue_attribute_value_options', 'color_code'],
            ['catalogue_attribute_value_options', 'legacy_id'],
            ['catalogue_attribute_values', 'catalogue_product_variant_id'],
        ];

        foreach ($cases as [$table, $column]) {
            $columns = $this->columns($table);

            $this->assertTrue(
                $columns[$column]['nullable'],
                "{$table}.{$column} must be nullable per docs/tasks/P-31-attribute-schema.md"
            );
        }
    }

    public function test_columns_the_document_does_not_mark_nullable_are_required(): void
    {
        $cases = [
            ['catalogue_product_types', 'code'],
            ['catalogue_product_types', 'sort'],
            ['catalogue_product_type_translations', 'locale'],
            ['catalogue_product_type_translations', 'name'],
            ['catalogue_attributes', 'code'],
            ['catalogue_attributes', 'value_type'],
            ['catalogue_attributes', 'is_selectable'],
            ['catalogue_attributes', 'is_multiple'],
            ['catalogue_attributes', 'status'],
            ['catalogue_attributes', 'sort'],
            ['catalogue_attribute_translations', 'locale'],
            ['catalogue_attribute_translations', 'name'],
            ['catalogue_type_attribute', 'sort'],
            ['catalogue_attribute_value_options', 'value'],
            ['catalogue_attribute_value_options', 'sort'],
            ['catalogue_attribute_value_option_translations', 'locale'],
            ['catalogue_attribute_value_option_translations', 'value'],
            ['catalogue_attribute_values', 'catalogue_product_id'],
            ['catalogue_attribute_values', 'catalogue_attribute_id'],
            ['catalogue_attribute_values', 'catalogue_attribute_value_option_id'],
            ['catalogue_attribute_values', 'sort'],
        ];

        foreach ($cases as [$table, $column]) {
            $columns = $this->columns($table);

            $this->assertFalse(
                $columns[$column]['nullable'],
                "{$table}.{$column} must not be nullable per docs/tasks/P-31-attribute-schema.md"
            );
        }
    }

    public function test_unique_keys_match_the_document(): void
    {
        $this->assertUniqueIndexOn('catalogue_product_types', ['code']);
        $this->assertUniqueIndexOn('catalogue_product_type_translations', ['catalogue_product_type_id', 'locale']);
        $this->assertUniqueIndexOn('catalogue_attributes', ['code']);
        $this->assertUniqueIndexOn('catalogue_attribute_translations', ['catalogue_attribute_id', 'locale']);
        $this->assertUniqueIndexOn('catalogue_attribute_value_options', ['catalogue_attribute_id', 'value']);
        $this->assertUniqueIndexOn('catalogue_attribute_value_option_translations', ['catalogue_attribute_value_option_id', 'locale']);
        $this->assertUniqueIndexOn('catalogue_attribute_values', [
            'catalogue_product_id', 'catalogue_product_variant_id', 'catalogue_attribute_id', 'catalogue_attribute_value_option_id',
        ]);
    }

    public function test_catalogue_type_attribute_primary_key_is_the_pair(): void
    {
        // "первинний ключ по парі, як у легасі" — no surrogate id, mirroring
        // legacy shop_type_features's own composite PRIMARY (type_id, feature_id).
        $this->assertFalse(Schema::hasColumn('catalogue_type_attribute', 'id'));

        $primary = collect(Schema::getIndexes('catalogue_type_attribute'))
            ->first(fn (array $index) => $index['primary']);

        $this->assertNotNull($primary, 'Expected a primary key on catalogue_type_attribute');
        $this->assertSame(['catalogue_product_type_id', 'catalogue_attribute_id'], $primary['columns']);
    }

    public function test_legacy_id_is_nullable_and_indexed_on_legacy_backed_tables(): void
    {
        // Deliberately excludes catalogue_type_attribute (no own id in
        // legacy shop_type_features either) and catalogue_attribute_values
        // (the document's own column list for that table omits legacy_id —
        // see the port report) and every translations table (their
        // (entity_id, locale) unique pair is the idempotency key instead,
        // per docs/architecture/rental-schema.md).
        $tables = [
            'catalogue_product_types',
            'catalogue_attributes',
            'catalogue_attribute_value_options',
        ];

        foreach ($tables as $table) {
            $columns = $this->columns($table);

            $this->assertArrayHasKey('legacy_id', $columns, "{$table} must have legacy_id");
            $this->assertTrue($columns['legacy_id']['nullable'], "{$table}.legacy_id must be nullable");

            $indexed = collect(Schema::getIndexes($table))
                ->contains(fn (array $index) => in_array('legacy_id', $index['columns'], true));

            $this->assertTrue($indexed, "{$table}.legacy_id must be indexed");
        }
    }

    public function test_catalogue_attribute_values_has_no_legacy_id_column(): void
    {
        // See the migration's docblock: the card's column list for this
        // table does not include legacy_id, unlike every other table in
        // this card — read literally rather than "corrected" to match
        // CLAUDE.md's general rule.
        $this->assertFalse(
            Schema::hasColumn('catalogue_attribute_values', 'legacy_id'),
            'catalogue_attribute_values must not have legacy_id — not in the document\'s column list'
        );
    }

    public function test_every_relationship_is_a_real_foreign_key_not_a_raw_number(): void
    {
        // Deviation 1: legacy shop_product_features is MyISAM with zero
        // foreign keys, so feature_value_id can point at a deleted row.
        // Every one of these must exist in information_schema, not merely
        // "look like an id column".
        $cases = [
            ['catalogue_product_type_translations', 'catalogue_product_type_translations_type_id_foreign'],
            ['catalogue_products', 'catalogue_products_catalogue_product_type_id_foreign'],
            ['catalogue_attributes', 'catalogue_attributes_parent_id_foreign'],
            ['catalogue_attribute_translations', 'catalogue_attribute_translations_attribute_id_foreign'],
            ['catalogue_type_attribute', 'catalogue_type_attribute_type_id_foreign'],
            ['catalogue_type_attribute', 'catalogue_type_attribute_attribute_id_foreign'],
            ['catalogue_attribute_value_options', 'catalogue_attribute_value_options_attribute_id_foreign'],
            ['catalogue_attribute_value_option_translations', 'catalogue_attr_value_option_translations_option_id_foreign'],
            ['catalogue_attribute_values', 'catalogue_attribute_values_product_id_foreign'],
            ['catalogue_attribute_values', 'catalogue_attribute_values_attribute_id_foreign'],
            ['catalogue_attribute_values', 'catalogue_attribute_values_option_id_foreign'],
            ['catalogue_attribute_values', 'catalogue_attribute_values_variant_id_foreign'],
        ];

        foreach ($cases as [$table, $constraint]) {
            $this->assertNotNull(
                $this->deleteRule($table, $constraint),
                "Expected a real foreign key {$constraint} on {$table}"
            );
        }
    }

    public function test_cascade_delete_rules_match_the_document(): void
    {
        // Translations, the type<->attribute pivot, the value dictionary
        // and its translations, and every FK on catalogue_attribute_values
        // cascade — none of these rows can outlive the parent they describe.
        $cases = [
            ['catalogue_product_type_translations', 'catalogue_product_type_translations_type_id_foreign'],
            ['catalogue_attribute_translations', 'catalogue_attribute_translations_attribute_id_foreign'],
            ['catalogue_type_attribute', 'catalogue_type_attribute_type_id_foreign'],
            ['catalogue_type_attribute', 'catalogue_type_attribute_attribute_id_foreign'],
            ['catalogue_attribute_value_options', 'catalogue_attribute_value_options_attribute_id_foreign'],
            ['catalogue_attribute_value_option_translations', 'catalogue_attr_value_option_translations_option_id_foreign'],
            ['catalogue_attribute_values', 'catalogue_attribute_values_product_id_foreign'],
            ['catalogue_attribute_values', 'catalogue_attribute_values_attribute_id_foreign'],
            ['catalogue_attribute_values', 'catalogue_attribute_values_option_id_foreign'],
            ['catalogue_attribute_values', 'catalogue_attribute_values_variant_id_foreign'],
        ];

        foreach ($cases as [$table, $constraint]) {
            $this->assertSame(
                'CASCADE',
                $this->deleteRule($table, $constraint),
                "{$table}.{$constraint} must cascade on delete"
            );
        }
    }

    public function test_restrict_delete_rules_match_the_document(): void
    {
        // P-31: "RESTRICT на видалення типу: тип із товарами не видаляється,
        // як категорія з товарами" — same reasoning as catalogue_categories'
        // own parent/canonical FKs. catalogue_attributes.parent_id is the
        // one FK the card leaves undecided; RESTRICT is the conservative
        // default this schema applies everywhere else it is not told
        // otherwise (flagged in the port report).
        $this->assertSame(
            'RESTRICT',
            $this->deleteRule('catalogue_products', 'catalogue_products_catalogue_product_type_id_foreign'),
            'catalogue_products.catalogue_product_type_id must restrict on delete'
        );
        $this->assertSame(
            'RESTRICT',
            $this->deleteRule('catalogue_attributes', 'catalogue_attributes_parent_id_foreign'),
            'catalogue_attributes.parent_id must restrict on delete (unspecified by the card — conservative default)'
        );
    }

    public function test_deleting_a_type_with_products_is_blocked(): void
    {
        $type = CatalogueProductType::create(['code' => 'tents', 'sort' => 1]);

        CatalogueProduct::create([
            'catalogue_product_type_id' => $type->id,
            'slug' => 'tent-blocked',
            'status' => 'published',
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);

        $this->expectException(QueryException::class);

        DB::table('catalogue_product_types')->where('id', $type->id)->delete();
    }

    public function test_multi_valued_pair_keeps_all_thirteen_values(): void
    {
        // ADR 0022 / P-31, "Багатозначність — завжди, а не за прапорцем":
        // up to 13 values on a single product+characteristic pair — the
        // schema places no additional constraint against it.
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => 'multi-valued-product',
            'status' => 'published',
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);
        $attribute = CatalogueAttribute::create([
            'code' => 'material-multi',
            'value_type' => AttributeValueType::Varchar,
            'is_selectable' => true,
            'is_multiple' => true,
            'status' => AttributeStatus::Public,
            'sort' => 1,
        ]);

        for ($i = 1; $i <= 13; $i++) {
            $option = CatalogueAttributeValueOption::create([
                'catalogue_attribute_id' => $attribute->id,
                'value' => "Material {$i}",
                'sort' => $i,
            ]);

            CatalogueAttributeValue::create([
                'catalogue_product_id' => $product->id,
                'catalogue_attribute_id' => $attribute->id,
                'catalogue_attribute_value_option_id' => $option->id,
                'sort' => $i,
            ]);
        }

        $this->assertSame(
            13,
            CatalogueAttributeValue::where('catalogue_product_id', $product->id)
                ->where('catalogue_attribute_id', $attribute->id)
                ->count()
        );
    }

    public function test_values_with_and_without_a_variant_coexist_on_the_same_pair(): void
    {
        // P-31, "Значення на варіанті": nullable, because 159 of 2 834
        // legacy links are variant-scoped and the rest are not — both
        // shapes must be able to share the same product+characteristic.
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => 'variant-scoped-product',
            'status' => 'published',
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'is_available' => true,
            'sort' => 1,
        ]);
        $attribute = CatalogueAttribute::create([
            'code' => 'colour-scoped',
            'value_type' => AttributeValueType::Color,
            'is_selectable' => true,
            'is_multiple' => false,
            'status' => AttributeStatus::Public,
            'sort' => 1,
        ]);
        $option = CatalogueAttributeValueOption::create([
            'catalogue_attribute_id' => $attribute->id,
            'value' => 'Khaki',
            'color_code' => 8420,
            'sort' => 1,
        ]);

        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id,
            'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id,
            'catalogue_product_variant_id' => null,
            'sort' => 1,
        ]);
        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id,
            'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id,
            'catalogue_product_variant_id' => $variant->id,
            'sort' => 2,
        ]);

        $this->assertSame(
            2,
            CatalogueAttributeValue::where('catalogue_product_id', $product->id)
                ->where('catalogue_attribute_id', $attribute->id)
                ->count()
        );
    }

    public function test_boolean_attribute_gets_real_dictionary_rows_not_an_id_shaped_0_or_1(): void
    {
        // Deviation 3: legacy's boolean feature_value_id holds a literal 0
        // or 1 — no dictionary row at all. Here a boolean characteristic's
        // values are two ordinary dictionary rows, and the foreign key
        // structurally forbids anything else — there is no id-shaped back
        // door left to fall into.
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => 'boolean-attribute-product',
            'status' => 'published',
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);
        $attribute = CatalogueAttribute::create([
            'code' => 'waterproof',
            'value_type' => AttributeValueType::Boolean,
            'is_selectable' => true,
            'is_multiple' => false,
            'status' => AttributeStatus::Public,
            'sort' => 1,
        ]);
        $yes = CatalogueAttributeValueOption::create([
            'catalogue_attribute_id' => $attribute->id,
            'value' => 'Так',
            'sort' => 1,
        ]);
        CatalogueAttributeValueOption::create([
            'catalogue_attribute_id' => $attribute->id,
            'value' => 'Ні',
            'sort' => 2,
        ]);

        $value = CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id,
            'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $yes->id,
            'sort' => 1,
        ]);

        $this->assertSame($yes->id, $value->catalogue_attribute_value_option_id);
        $this->assertSame(
            2,
            CatalogueAttributeValueOption::where('catalogue_attribute_id', $attribute->id)->count(),
            'a boolean characteristic must have exactly its two dictionary rows'
        );

        // The structural guarantee: an id that is not a real dictionary row
        // (the legacy 0/1 shape) is rejected by the foreign key, not merely
        // "unusual".
        $this->expectException(QueryException::class);

        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id,
            'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => 0,
            'sort' => 2,
        ]);
    }

    public function test_object_graph_saves_without_errors(): void
    {
        // "тип ↔ характеристики (багато-до-багатьох), характеристика ->
        // словник, товар -> значення, значення -> варіант" — the full graph
        // the card's "Готово, коли" describes.
        $type = CatalogueProductType::create(['code' => 'backpacks', 'sort' => 1]);
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'catalogue_product_type_id' => $type->id,
            'slug' => 'backpack-70',
            'status' => 'published',
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'is_available' => true,
            'sort' => 1,
        ]);

        $attribute = CatalogueAttribute::create([
            'code' => 'material-graph',
            'value_type' => AttributeValueType::Varchar,
            'is_selectable' => true,
            'is_multiple' => false,
            'status' => AttributeStatus::Public,
            'sort' => 1,
        ]);
        $type->attributes()->attach($attribute->id, ['sort' => 1]);

        $option = CatalogueAttributeValueOption::create([
            'catalogue_attribute_id' => $attribute->id,
            'value' => 'Cordura',
            'sort' => 1,
        ]);

        $value = CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id,
            'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id,
            'catalogue_product_variant_id' => $variant->id,
            'sort' => 1,
        ]);

        $this->assertTrue($type->attributes->contains($attribute));
        $this->assertTrue($attribute->valueOptions->contains($option));
        $this->assertTrue($product->attributeValues->contains($value));
        $this->assertTrue($variant->attributeValues->contains($value));
        $this->assertSame($type->id, $product->type->id);
    }
}
