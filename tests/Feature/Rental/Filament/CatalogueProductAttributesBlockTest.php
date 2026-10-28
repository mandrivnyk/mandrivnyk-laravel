<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Catalogue\AttributesBlockPresenter;
use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeTranslation;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueAttributeValueOptionTranslation;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductType;
use App\Modules\Rental\Models\CatalogueProductTypeTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-300-two-thousand-values-that-nobody-can-see.md: the read-only
 * "Характеристики" block on the product card. Everything that reads the
 * screen goes through a real HTTP request (`$this->get`), as the variants
 * block's test does; only the save comparison uses Livewire, because the
 * save is a Livewire call.
 */
class CatalogueProductAttributesBlockTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function makeProduct(?CatalogueProductType $type = null): CatalogueProduct
    {
        $this->seq++;
        $category = CatalogueCategory::create(['sort' => $this->seq, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'catalogue_product_type_id' => $type?->id,
            'slug' => "attr-product-{$this->seq}",
            'is_rentable' => true,
            'servicing_days' => 1,
        ]);
    }

    private function makeType(string $code = 'tents', array $names = ['ru' => 'Палатки']): CatalogueProductType
    {
        $type = CatalogueProductType::create(['code' => $code, 'sort' => 1]);
        foreach ($names as $locale => $name) {
            CatalogueProductTypeTranslation::create(['catalogue_product_type_id' => $type->id, 'locale' => $locale, 'name' => $name]);
        }

        return $type;
    }

    /**
     * @param  array<string, string>  $names
     */
    private function makeAttribute(CatalogueProductType $type, string $code, array $names, int $sort, array $extra = [], bool $link = true): CatalogueAttribute
    {
        $attribute = CatalogueAttribute::create(array_merge([
            'code' => $code,
            'value_type' => AttributeValueType::Varchar,
            'is_selectable' => true,
            'is_multiple' => true,
            'status' => AttributeStatus::Public,
            'sort' => $sort,
        ], $extra));
        foreach ($names as $locale => $name) {
            CatalogueAttributeTranslation::create(['catalogue_attribute_id' => $attribute->id, 'locale' => $locale, 'name' => $name]);
        }
        if ($link) {
            $type->attributes()->attach($attribute->id, ['sort' => $sort]);
        }

        return $attribute;
    }

    private function give(CatalogueProduct $product, CatalogueAttribute $attribute, string $text, array $option = [], ?CatalogueProductVariant $variant = null, array $translations = []): CatalogueAttributeValue
    {
        $this->seq++;
        $opt = CatalogueAttributeValueOption::create(array_merge([
            'catalogue_attribute_id' => $attribute->id,
            'value' => $text,
            'sort' => $this->seq,
        ], $option));
        foreach ($translations as $locale => $value) {
            CatalogueAttributeValueOptionTranslation::create(['catalogue_attribute_value_option_id' => $opt->id, 'locale' => $locale, 'value' => $value]);
        }

        return CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id,
            'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $opt->id,
            'catalogue_product_variant_id' => $variant?->id,
            'sort' => $this->seq,
        ]);
    }

    private function html(CatalogueProduct $product): string
    {
        $response = $this->actingAs(User::factory()->staff()->create())
            ->get(EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]));
        $response->assertOk();

        return $response->getContent();
    }

    private function valueTexts(string $html): array
    {
        preg_match_all('/<div data-attribute-value>(.*?)<\/div>/su', $html, $m);

        return array_map(fn ($t) => trim(preg_replace('/\s+/u', ' ', strip_tags($t))), $m[1]);
    }

    public function test_the_card_shows_the_type_by_name_and_every_row_in_the_database(): void
    {
        $type = $this->makeType();
        $product = $this->makeProduct($type);
        $brand = $this->makeAttribute($type, 'brand', ['ru' => 'Бренд'], 1);
        $weight = $this->makeAttribute($type, 'weight', ['ru' => 'Вес'], 2);
        $this->give($product, $brand, 'Alfa');
        $this->give($product, $weight, '2 kg');
        $this->give($product, $weight, '3 kg');

        $html = $this->html($product);

        $this->assertStringContainsString('Тип товару: <strong>Палатки</strong>', $html);
        $this->assertSame(3, $product->attributeValues()->count());
        $this->assertSame(['Alfa', '2 kg', '3 kg'], $this->valueTexts($html), 'as many values on screen as rows in the database, in type order');
        $this->assertSame(2, substr_count($html, 'data-attribute-row'));
    }

    public function test_a_characteristic_with_thirteen_values_shows_all_thirteen(): void
    {
        $type = $this->makeType();
        $product = $this->makeProduct($type);
        $size = $this->makeAttribute($type, 'size', ['ru' => 'Размер'], 1);
        foreach (range(1, 13) as $i) {
            $this->give($product, $size, "S-{$i}");
        }

        $texts = $this->valueTexts($this->html($product));

        $this->assertCount(13, $texts);
        $this->assertSame(array_map(fn ($i) => "S-{$i}", range(1, 13)), $texts);
    }

    public function test_a_variants_value_is_marked_and_not_merged_with_the_products_own(): void
    {
        $type = $this->makeType();
        $product = $this->makeProduct($type);
        $colour = $this->makeAttribute($type, 'colour', ['ru' => 'Цвет'], 1);
        $variant = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => VariantCondition::New, 'article' => 'ART-77']);
        CatalogueVariantTranslation::create(['catalogue_product_variant_id' => $variant->id, 'locale' => 'ru', 'name' => 'Цвет: красный']);
        $this->give($product, $colour, 'зелёный');
        $this->give($product, $colour, 'красный', variant: $variant);

        $html = $this->html($product);

        $this->assertSame(1, substr_count($html, 'data-variant-value'), 'only the variant value is marked');
        $this->assertMatchesRegularExpression('/зелёный\s*(?:<!--.*?-->\s*)*<\/div>/us', $html, 'the product value carries no marker');
        $this->assertMatchesRegularExpression('/красный\s*(?:<!--.*?-->\s*)*<span[^>]*data-variant-value[^>]*>лише варіант: артикул ART-77, новий \(Цвет: красный\)/us', $html);
    }

    public function test_a_composite_reads_as_one_measurement_under_the_containers_name(): void
    {
        $type = $this->makeType();
        $product = $this->makeProduct($type);
        $container = $this->makeAttribute($type, 'dims', ['ru' => 'Габаритные размеры'], 1, ['value_type' => AttributeValueType::Dimension3dLength]);
        foreach ([2 => '29 cm', 0 => '50 cm', 1 => '34 cm'] as $index => $text) {
            $component = $this->makeAttribute($type, "dims.{$index}", ['ru' => "Габаритные размеры.{$index}"], 9, [
                'value_type' => AttributeValueType::DimensionLength, 'unit' => 'm', 'parent_id' => $container->id, 'component_index' => $index,
            ], link: false);
            $this->give($product, $component, $text, ['unit' => 'cm']);
        }

        $html = $this->html($product);

        $this->assertSame(['50 cm × 34 cm × 29 cm'], $this->valueTexts($html), 'one value, components in index order');
        $this->assertSame(1, substr_count($html, 'data-attribute-row'));
        $this->assertStringNotContainsString('Габаритные размеры.0', $html, 'no fragments listed as rows');
        $this->assertStringContainsString('Габаритные размеры', $html);
    }

    public function test_the_unit_is_not_printed_twice_but_a_bare_number_gets_it(): void
    {
        $type = $this->makeType();
        $product = $this->makeProduct($type);
        $weight = $this->makeAttribute($type, 'weight', ['ru' => 'Вес'], 1, ['value_type' => AttributeValueType::DimensionWeight, 'unit' => 'kg']);
        $volume = $this->makeAttribute($type, 'volume', ['ru' => 'Объём'], 2, ['value_type' => AttributeValueType::DimensionVolume, 'unit' => 'l']);
        $this->give($product, $weight, '3 kg', ['unit' => 'kg']);
        $this->give($product, $weight, '200 g', ['unit' => 'g']);
        $this->give($product, $volume, '40');

        $texts = $this->valueTexts($this->html($product));

        $this->assertSame(['3 kg', '200 g', '40 l'], $texts);
    }

    public function test_names_follow_ru_then_uk_then_the_code(): void
    {
        $type = $this->makeType('only-uk', ['uk' => 'Намети']);
        $product = $this->makeProduct($type);
        $a = $this->makeAttribute($type, 'both', ['uk' => 'Українською', 'ru' => 'По-русски'], 1);
        $b = $this->makeAttribute($type, 'only_uk_name', ['uk' => 'Лише укр'], 2);
        $c = $this->makeAttribute($type, 'nameless_code', [], 3);
        $this->give($product, $a, 'x', translations: ['uk' => 'ікс', 'ru' => 'икс']);
        $this->give($product, $b, 'y', translations: ['uk' => 'ігрек']);
        $this->give($product, $c, 'z');

        $html = $this->html($product);

        $this->assertStringContainsString('Намети', $html, 'a type with only uk shows the uk name');
        $this->assertStringContainsString('По-русски', $html);
        $this->assertStringNotContainsString('Українською', $html);
        $this->assertStringContainsString('Лише укр', $html);
        $this->assertStringContainsString('nameless_code', $html, 'no name in any locale: the code, not an empty place');
        $this->assertSame(['икс', 'ігрек', 'z'], $this->valueTexts($html));
    }

    public function test_the_unfilled_count_is_one_line_and_unfilled_rows_are_not_listed(): void
    {
        $type = $this->makeType();
        $product = $this->makeProduct($type);
        $filled = $this->makeAttribute($type, 'a', ['ru' => 'Заполнено'], 1);
        $this->makeAttribute($type, 'b', ['ru' => 'Пустое один'], 2);
        $this->makeAttribute($type, 'c', ['ru' => 'Пустое два'], 3);
        $this->give($product, $filled, 'ok');

        $html = $this->html($product);

        $this->assertMatchesRegularExpression('/У типу 3 характеристик; не заповнено: 2\./u', $html);
        $this->assertStringNotContainsString('Пустое один', $html);
        $this->assertStringNotContainsString('Не указано', $html);
    }

    public function test_a_product_without_a_type_says_so_in_words(): void
    {
        $html = $this->html($this->makeProduct());

        $this->assertStringContainsString('Тип товару не вказано', $html);
        $this->assertStringContainsString('У цього товару немає жодного значення характеристики.', $html);
        $this->assertStringNotContainsString('не заповнено:', $html);
    }

    public function test_a_product_with_a_type_and_no_values_says_so_and_counts_all_unfilled(): void
    {
        $type = $this->makeType();
        $this->makeAttribute($type, 'a', ['ru' => 'А'], 1);
        $this->makeAttribute($type, 'b', ['ru' => 'Б'], 2);

        $html = $this->html($this->makeProduct($type));

        $this->assertStringContainsString('У цього товару немає жодного значення характеристики.', $html);
        $this->assertStringContainsString('не заповнено: 2', $html);
    }

    public function test_a_value_the_type_does_not_list_is_still_shown_and_marked(): void
    {
        $type = $this->makeType();
        $product = $this->makeProduct($type);
        $foreign = $this->makeAttribute($type, 'foreign', ['ru' => 'Чужая'], 1, link: false);
        $this->give($product, $foreign, 'stray');

        $html = $this->html($product);

        $this->assertSame(['stray'], $this->valueTexts($html));
        $this->assertStringContainsString('поза набором типу', $html);
    }

    public function test_the_create_page_has_no_block_because_there_is_no_product_yet(): void
    {
        $response = $this->actingAs(User::factory()->staff()->create())->get(CreateCatalogueProduct::getUrl());

        $response->assertOk();
        $this->assertStringNotContainsString('Чому характеристики тут не редагуються', $response->getContent());
    }

    public function test_the_block_carries_the_ownership_sentence_of_adr_0029(): void
    {
        $html = preg_replace('/\s+/u', ' ', $this->html($this->makeProduct($this->makeType())));

        $this->assertStringContainsString('Чому характеристики тут не редагуються', $html);
        $this->assertStringContainsString('поки лишається системою обліку', $html);
        $this->assertStringContainsString('правка тут зникла б при наступному імпорті', $html);
        $this->assertStringContainsString('у старій адмінці (Webasyst)', $html);
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_values(): void
    {
        $type = $this->makeType();
        $attribute = $this->makeAttribute($type, 'many', ['ru' => 'Много'], 1);
        $small = $this->makeProduct($type);
        $this->give($small, $attribute, 'one');
        $big = $this->makeProduct($type);
        foreach (range(1, 30) as $i) {
            $this->give($big, $attribute, "v{$i}", translations: ['ru' => "в{$i}"]);
        }

        $count = function (CatalogueProduct $p): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            AttributesBlockPresenter::build($p->fresh());

            return count(DB::getQueryLog());
        };

        $this->assertSame($count($small), $count($big));
    }

    public function test_saving_the_product_writes_no_row_of_the_characteristic_tables(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $type = $this->makeType();
        $product = $this->makeProduct($type);
        $a = $this->makeAttribute($type, 'a', ['ru' => 'А'], 1);
        $variant = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => VariantCondition::Used, 'article' => 'S-1']);
        $this->give($product, $a, 'one');
        $this->give($product, $a, 'two');
        $this->give($product, $a, 'three', variant: $variant);

        $snapshot = fn () => [
            DB::table('catalogue_attribute_values')->orderBy('id')->get()->toJson(),
            DB::table('catalogue_attributes')->orderBy('id')->get()->toJson(),
            DB::table('catalogue_attribute_value_options')->orderBy('id')->get()->toJson(),
            DB::table('catalogue_type_attribute')->get()->toJson(),
            DB::table('catalogue_products')->where('id', $product->id)->value('catalogue_product_type_id'),
        ];
        $before = $snapshot();

        $page = Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()]);
        $this->assertSame([], array_filter(array_keys($page->get('data')), fn ($key) => str_contains((string) $key, 'attribute')), 'the form state carries no characteristic');
        $page->fillForm(['slug' => 'attr-saved', 'servicing_days' => 2])->call('save')->assertHasNoFormErrors();

        $this->assertSame('attr-saved', $product->fresh()->slug, 'the save really happened');
        $this->assertSame($before, $snapshot(), 'byte for byte the same');
    }
}
