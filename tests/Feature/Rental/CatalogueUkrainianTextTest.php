<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Catalogue\AttributesBlockPresenter;
use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeTranslation;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueAttributeValueOptionTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductType;
use App\Modules\Rental\Models\CatalogueProductTypeTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Database\Seeders\CatalogueUkrainianTextSeeder as Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-652. The characteristics were half Russian on the Ukrainian storefront because the DATA had no
 * Ukrainian row, not because the presenter was wrong. These tests check the rows the seeder writes and
 * then read one of them back through the presenter the storefront uses - the only place that proves a
 * visitor sees the Ukrainian word.
 */
class CatalogueUkrainianTextTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private int $seq = 0;

    private function type(string $code, string $ru): CatalogueProductType
    {
        $type = CatalogueProductType::create(['code' => $code, 'sort' => ++$this->seq]);
        CatalogueProductTypeTranslation::create(['catalogue_product_type_id' => $type->id, 'locale' => 'ru', 'name' => $ru]);

        return $type;
    }

    private function attribute(CatalogueProductType $type, string $uk, string $ru): CatalogueAttribute
    {
        $attribute = CatalogueAttribute::create([
            'code' => 'attr-'.++$this->seq, 'value_type' => AttributeValueType::Varchar, 'is_selectable' => true,
            'is_multiple' => true, 'status' => AttributeStatus::Public, 'sort' => $this->seq,
        ]);
        CatalogueAttributeTranslation::create(['catalogue_attribute_id' => $attribute->id, 'locale' => 'uk', 'name' => $uk]);
        CatalogueAttributeTranslation::create(['catalogue_attribute_id' => $attribute->id, 'locale' => 'ru', 'name' => $ru]);
        $type->attributes()->attach($attribute->id, ['sort' => $this->seq]);

        return $attribute;
    }

    /** One option with its Russian row, given to the product; `$uk` null means no Ukrainian row at all. */
    private function option(CatalogueProduct $product, CatalogueAttribute $attribute, string $ru, ?string $uk = null): CatalogueAttributeValueOption
    {
        $option = CatalogueAttributeValueOption::create(['catalogue_attribute_id' => $attribute->id, 'value' => $ru, 'sort' => ++$this->seq]);
        CatalogueAttributeValueOptionTranslation::create(['catalogue_attribute_value_option_id' => $option->id, 'locale' => 'ru', 'value' => $ru]);
        if ($uk !== null) {
            CatalogueAttributeValueOptionTranslation::create(['catalogue_attribute_value_option_id' => $option->id, 'locale' => 'uk', 'value' => $uk]);
        }
        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id, 'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id, 'sort' => ++$this->seq,
        ]);

        return $option;
    }

    private function aProduct(string $slug, ?CatalogueProductType $type = null): CatalogueProduct
    {
        $product = $this->product($slug);
        if ($type !== null) {
            $product->update(['catalogue_product_type_id' => $type->id]);
        }

        return $product->fresh();
    }

    private function uk(string $table, string $key, int $id, string $column): ?string
    {
        return DB::table($table)->where($key, $id)->where('locale', 'uk')->value($column);
    }

    public function test_every_product_type_gets_its_ukrainian_name_and_the_russian_one_stays(): void
    {
        $types = [];
        foreach (Seeder::TYPE_NAMES as $code => $ukrainian) {
            $types[$code] = $this->type($code, 'ru-'.$code);
        }

        $written = Seeder::apply();

        $this->assertSame(24, $written['types'], 'all 24 types were without a uk name on dev');
        foreach (Seeder::TYPE_NAMES as $code => $ukrainian) {
            $this->assertSame($ukrainian, $this->uk('catalogue_product_type_translations', 'catalogue_product_type_id', $types[$code]->id, 'name'), $code);
            $this->assertSame('ru-'.$code, DB::table('catalogue_product_type_translations')
                ->where('catalogue_product_type_id', $types[$code]->id)->where('locale', 'ru')->value('name'), 'the Russian row stays as the fallback');
        }
        $this->assertSame('Рюкзаки і сумки', Seeder::TYPE_NAMES['type-23'], 'the name the owner wrote for the type of the backpacks');
    }

    public function test_the_booleans_the_colour_and_the_two_brands_are_written_and_a_number_is_not_touched(): void
    {
        $type = $this->type('type-24', 'Палатки');
        $product = $this->aProduct('prokat-test', $type);
        $waterproof = $this->attribute($type, 'Водостійкість', 'Водостойкость');
        $awning = $this->attribute($type, 'Тамбур', 'Тамбур');
        $colour = $this->attribute($type, 'Колір', 'Цвет');
        $child = $this->attribute($type, 'Стать', 'Пол');
        $brand = $this->attribute($type, 'Бренд', 'Бренд');
        $height = $this->attribute($type, 'Висота', 'Высота');

        $no = $this->option($product, $waterproof, 'Нет');
        $yes = $this->option($product, $awning, 'Да');
        // On dev these two already HAVE a uk row - holding the Russian word itself, copied, not translated.
        $orange = $this->option($product, $colour, 'оранжевый', 'оранжевый ');
        $girl = $this->option($product, $child, 'девочка', 'девочка');
        $tribe = $this->option($product, $brand, 'Tribe (Украина)');
        $size = $this->option($product, $height, '50 l');

        Seeder::apply();

        $value = fn (CatalogueAttributeValueOption $o) => $this->uk('catalogue_attribute_value_option_translations', 'catalogue_attribute_value_option_id', $o->id, 'value');
        $this->assertSame('Ні', $value($no));
        $this->assertSame('Так', $value($yes));
        $this->assertSame('оранжевий', $value($orange), 'a uk row holding the Russian text is overwritten');
        $this->assertSame('дівчинка', $value($girl));
        $this->assertSame('Tribe (Україна)', $value($tribe), 'the country, not the Latin brand');
        $this->assertNull($value($size), 'a number is not "translated": nothing is written for it');
        $this->assertSame('Нет', DB::table('catalogue_attribute_value_option_translations')
            ->where('catalogue_attribute_value_option_id', $no->id)->where('locale', 'ru')->value('value'), 'the Russian row is kept as the fallback');
    }

    /** The one proof a visitor cares about: the presenter the storefront reads prints the Ukrainian word. */
    public function test_the_ukrainian_page_prints_the_ukrainian_value_and_the_type_name(): void
    {
        $type = $this->type('type-23', 'Рюкзаки и сумки');
        $product = $this->aProduct('prokat-backpack', $type);
        $waterproof = $this->attribute($type, 'Непромокальний', 'Непромокаемый');
        $this->option($product, $waterproof, 'Нет');

        $before = AttributesBlockPresenter::build(CatalogueProduct::find($product->id), 'uk');
        $this->assertSame('Рюкзаки и сумки', $before['typeName'], 'before the data: the Russian name is all there is');
        $this->assertSame('Нет', $before['rows'][0]['entries'][0]['text']);

        Seeder::apply();

        $after = AttributesBlockPresenter::build(CatalogueProduct::find($product->id), 'uk');
        $this->assertSame('Рюкзаки і сумки', $after['typeName']);
        $this->assertSame('Ні', $after['rows'][0]['entries'][0]['text']);
    }

    public function test_the_used_variant_of_product_32_gets_its_ukrainian_caption(): void
    {
        $product = $this->aProduct('prokat-alfa3');
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => '3300.00',
            'article' => 'alfa-3', 'is_available' => true, 'sort' => 1,
        ]);
        $variant->translations()->create(['locale' => 'ru', 'name' => 'Цвет: хаки (зеленый), БУ!']);

        $written = Seeder::apply();

        $this->assertSame(1, $written['variants']);
        $this->assertSame('Колір: хакі (зелений)', $this->uk('catalogue_variant_translations', 'catalogue_product_variant_id', $variant->id, 'name'));
        $this->assertSame('Цвет: хаки (зеленый), БУ!', DB::table('catalogue_variant_translations')
            ->where('catalogue_product_variant_id', $variant->id)->where('locale', 'ru')->value('name'), 'the Russian caption stays');
    }

    public function test_a_wording_somebody_typed_is_left_alone_and_a_second_run_writes_nothing(): void
    {
        $type = $this->type('type-24', 'Палатки');
        $product = $this->aProduct('prokat-typed', $type);
        $waterproof = $this->attribute($type, 'Водостійкість', 'Водостойкость');
        // On dev one of the seventeen "Нет" options already reads «немає». That is somebody's choice.
        $chosen = $this->option($product, $waterproof, 'Нет', 'немає');

        $first = Seeder::apply();

        $this->assertSame('немає', $this->uk('catalogue_attribute_value_option_translations', 'catalogue_attribute_value_option_id', $chosen->id, 'value'));
        $this->assertSame(1, $first['types'], 'the type had no uk name');

        $second = Seeder::apply();

        $this->assertSame(['types' => 0, 'values' => 0, 'variants' => 0], $second, 'nothing the second time');
    }

    public function test_an_empty_catalogue_is_not_an_error(): void
    {
        $this->assertSame(['types' => 0, 'values' => 0, 'variants' => 0], Seeder::apply());
    }
}
