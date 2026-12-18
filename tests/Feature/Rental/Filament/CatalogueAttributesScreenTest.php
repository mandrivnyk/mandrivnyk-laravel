<?php

namespace Tests\Feature\Rental\Filament;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Rental\Catalogue\AttributeDictionary;
use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Filament\Pages\CatalogueAttributesScreen;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-301-the-dictionary-of-attributes-has-no-screen.md: the read-only screen of the characteristics.
 *
 * The fixture is small and every number in it is known by hand: three types (2, 1 and 0 products), a characteristic in two
 * types (`Вес`, ru and uk names), one with a `uk` name only, one with no name and no value at all, a 3d container with two
 * components of which one carries a value. The numbers are then checked against a second, independent count in plain SQL.
 * The real figures (158, 24, 241) were measured on the dev base by the card's report, not here.
 */
class CatalogueAttributesScreenTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/catalogue-attributes';

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();

        // P-673: as a member of staff with no language of his own sees the panel. The labels are
        // `__()` now, and this test builds the screen WITHOUT a request, so no middleware pins the
        // language and `app.locale` - `en`, the state nobody is ever in - would answer instead. Over
        // HTTP the panel pins it itself (SetAdminLocale), and `AdminLocaleTest` holds that `en` is
        // still what an untouched application says, so the pin stays here and not in `Tests\TestCase`.
        app()->setLocale((string) config('locales.default'));

        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        $types = [];
        foreach (['t1' => 'Палатки', 't2' => 'Спальники', 't3' => 'Порожній тип'] as $key => $name) {
            $types[$key] = CatalogueProductType::create(['code' => $key, 'sort' => count($types) + 1]);
            $types[$key]->translations()->create(['locale' => 'ru', 'name' => $name]);
            $this->id[$key] = $types[$key]->id;
        }
        $products = [];
        foreach (['p1' => 't1', 'p2' => 't1', 'p3' => 't2'] as $key => $type) {
            $products[$key] = CatalogueProduct::create([
                'catalogue_category_id' => $category->id, 'slug' => $key, 'status' => 'published', 'servicing_days' => 1,
                'catalogue_product_type_id' => $types[$type]->id,
            ]);
        }

        $make = function (string $key, AttributeValueType $type, array $names, array $extra = []) {
            $a = CatalogueAttribute::create($extra + ['code' => $key, 'value_type' => $type, 'status' => AttributeStatus::Public, 'sort' => count($this->id)]);
            foreach ($names as $locale => $name) {
                $a->translations()->create(['locale' => $locale, 'name' => $name]);
            }
            $this->id[$key] = $a->id;

            return $a;
        };
        $weight = $make('weight', AttributeValueType::DimensionWeight, ['uk' => 'Вага', 'ru' => 'Вес'], ['unit' => 'kg']);
        $color = $make('color', AttributeValueType::Varchar, ['uk' => 'Колір']);
        $make('bare', AttributeValueType::Boolean, []);
        $box = $make('box', AttributeValueType::Dimension3dLength, ['ru' => 'Габариты']);
        $make('box_w', AttributeValueType::DimensionLength, ['ru' => 'Ширина'], ['parent_id' => $box->id, 'component_index' => 0]);
        $make('box_h', AttributeValueType::DimensionLength, ['ru' => 'Высота'], ['parent_id' => $box->id, 'component_index' => 1]);

        // the order inside a type is the pair's `sort`, not the attribute's: weight is first in t2, second in t1
        $types['t1']->attributes()->attach([$weight->id => ['sort' => 2], $color->id => ['sort' => 1]]);
        $types['t2']->attributes()->attach([$weight->id => ['sort' => 1], $box->id => ['sort' => 2]]);

        $value = function (string $attr, string $product, string $text) use ($products): void {
            $option = CatalogueAttributeValueOption::create(['catalogue_attribute_id' => $this->id[$attr], 'value' => $text]);
            CatalogueAttributeValue::create([
                'catalogue_product_id' => $products[$product]->id, 'catalogue_attribute_id' => $this->id[$attr],
                'catalogue_attribute_value_option_id' => $option->id, 'sort' => 0,
            ]);
        };
        $value('weight', 'p1', '1');
        $value('weight', 'p2', '2');
        $value('color', 'p1', 'red');
        $value('color', 'p1', 'blue'); // two values on ONE product count as one product
        $value('box_h', 'p3', '30');
    }

    private function html(string $query = ''): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())->get(self::URL.$query)->assertOk()->getContent();
    }

    /** @return array<string, array{id:int,types:int,products:int}> keyed by code */
    private function rowsByCode(): array
    {
        return collect(AttributeDictionary::attributes())->keyBy('code')->all();
    }

    public function test_the_page_opens_over_http_for_every_user_of_the_panel_and_not_for_a_guest(): void
    {
        $this->html();
        $this->actingAs(User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]))->get(self::URL)->assertOk();
        $this->actingAs(User::factory()->create())->get(self::URL)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->get(self::URL)->assertRedirect('/admin/login');
    }

    public function test_the_entry_is_in_the_menu(): void
    {
        $this->actingAs(User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]));
        $labels = collect(filament()->getNavigation())->flatMap(fn ($g) => collect($g->getItems())->map(fn ($i) => $i->getLabel()))->all();

        $this->assertContains('Характеристики', $labels);
        $this->get('/admin')->assertOk()->assertSee(self::URL, false);
    }

    public function test_every_characteristic_is_on_the_page_and_the_count_is_the_count_in_the_base(): void
    {
        $html = $this->html();

        $this->assertSame(6, DB::table('catalogue_attributes')->count());
        $this->assertSame(6, substr_count($html, 'data-attr-row="'));
        $this->assertMatchesRegularExpression('/data-attr-total>\s*6\s*</', $html);
        foreach ($this->rowsByCode() as $row) {
            $this->assertSame(1, substr_count($html, 'data-attr-row="'.$row['id'].'"'));
        }
    }

    public function test_types_and_products_per_characteristic_equal_an_independent_count(): void
    {
        foreach ($this->rowsByCode() as $code => $row) {
            $types = DB::selectOne('select count(distinct catalogue_product_type_id) c from catalogue_type_attribute where catalogue_attribute_id = ?', [$row['id']])->c;
            $products = DB::selectOne('select count(distinct catalogue_product_id) c from catalogue_attribute_values where catalogue_attribute_id = ?', [$row['id']])->c;
            $this->assertSame((int) $types, $row['types'], "types of {$code}");
            $this->assertSame((int) $products, $row['products'], "products of {$code}");
        }
        $rows = $this->rowsByCode();
        $this->assertSame([2, 2], [$rows['weight']['types'], $rows['weight']['products']]);
        $this->assertSame([1, 1], [$rows['color']['types'], $rows['color']['products']], 'two values on one product are one product');
    }

    public function test_the_name_is_ru_then_uk_then_the_code(): void
    {
        $rows = $this->rowsByCode();

        $this->assertSame('Вес', $rows['weight']['name']);
        $this->assertSame('Колір', $rows['color']['name']);
        $this->assertSame('bare', $rows['bare']['name']);
    }

    public function test_the_characteristics_without_a_value_are_shown_and_named(): void
    {
        $html = $this->html();

        $this->assertSame(2, substr_count($html, 'data-attr-empty="unused"'), 'bare and the component without a value');
        $this->assertMatchesRegularExpression('/Без жодного значення: 3\./', $html, 'the unused bare, the container and the component without a value');
        $this->assertStringContainsString('<code>bare</code>', $html);
        $this->assertStringContainsString('жодного значення', $html);
    }

    public function test_a_container_reads_as_a_container_and_says_where_its_values_are(): void
    {
        $rows = $this->rowsByCode();
        $this->assertTrue($rows['box']['isContainer']);
        $this->assertSame(0, $rows['box']['products']);
        $this->assertSame(2, $rows['box']['components']);
        $this->assertSame(1, $rows['box']['componentProducts']);
        $this->assertSame('Габариты', $rows['box_h']['parentName']);

        $html = $this->html();
        $this->assertStringContainsString('складена, складових: 2', $html);
        $this->assertStringContainsString('(складові: 1)', $html);
        $this->assertStringContainsString('складова «Габариты», № 1', $html);
        $this->assertStringContainsString('data-attr-empty="container"', $html);
    }

    public function test_the_page_says_it_is_a_snapshot_and_that_the_check_is_not_available(): void
    {
        $html = $this->html();

        $this->assertStringContainsString('data-attr-snapshot', $html);
        $this->assertStringContainsString('Це знімок, а не живе джерело', $html);
        $this->assertStringContainsString('rental:catalogue:features:verify', $html);
        $this->assertStringContainsString('зараз недоступна', $html);
        $this->assertStringContainsString('ADR 0029', $html);
    }

    public function test_the_types_look_shows_every_type_every_link_and_the_order_of_the_pair(): void
    {
        $html = $this->html('?look=types');

        $this->assertSame(3, substr_count($html, 'data-attr-type="'), 'every type, also the one without products');
        $this->assertSame(4, substr_count($html, 'data-attr-link="'));
        $this->assertSame(DB::table('catalogue_type_attribute')->count(), substr_count($html, 'data-attr-link="'));
        $this->assertMatchesRegularExpression('/data-attr-links>\s*4\s*</', $html);
        $this->assertMatchesRegularExpression('/data-attr-types>\s*3\s*</', $html);

        $types = collect(AttributeDictionary::types())->keyBy('id');
        $this->assertSame(['Колір', 'Вес'], array_column($types[$this->id['t1']]['attributes'], 'name'), 'sort 1 then 2 in t1');
        $this->assertSame(['Вес', 'Габариты'], array_column($types[$this->id['t2']]['attributes'], 'name'), 'weight is first in t2');
        $this->assertSame([2, 1, 0], [$types[$this->id['t1']]['products'], $types[$this->id['t2']]['products'], $types[$this->id['t3']]['products']]);
        $this->assertSame([], $types[$this->id['t3']]['attributes'], 'an empty type is shown, not hidden');
    }

    public function test_the_switch_changes_the_look_and_the_look_is_in_the_address(): void
    {
        $component = Livewire::actingAs(User::factory()->fullAccess()->create())->test(CatalogueAttributesScreen::class);
        $component->assertSet('look', 'list')->assertSeeHtml('data-attr-list');
        $component->call('show', 'types')->assertSet('look', 'types')->assertSeeHtml('data-attr-type="'.$this->id['t1'].'"')->assertDontSeeHtml('data-attr-list');
        $component->call('show', 'rubbish')->assertSet('look', 'list');
    }

    public function test_every_table_is_lit_under_the_pointer_by_the_shared_class(): void
    {
        foreach (['', '?look=types'] as $query) {
            $html = $this->html($query);
            preg_match_all('/<table\b[^>]*>/', $html, $tables);
            $own = array_filter($tables[0], fn ($t) => str_contains($t, 'adm-attr-table'));
            $this->assertNotEmpty($own);
            foreach ($own as $tag) {
                $this->assertStringContainsString('adm-rows', $tag);
            }
        }
    }

    public function test_the_screen_writes_nothing(): void
    {
        $tables = ['catalogue_attributes', 'catalogue_attribute_translations', 'catalogue_attribute_values', 'catalogue_attribute_value_options',
            'catalogue_type_attribute', 'catalogue_product_types', 'catalogue_product_type_translations', 'catalogue_products'];
        $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy(DB::raw('1'))->get()->toJson()])->all();
        $before = $snapshot();

        $this->html();
        $this->html('?look=types');
        Livewire::actingAs(User::factory()->fullAccess()->create())->test(CatalogueAttributesScreen::class)->call('show', 'types')->call('show', 'list');

        $this->assertSame($before, $snapshot());
    }

    public function test_the_number_of_queries_does_not_depend_on_the_number_of_rows(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            AttributeDictionary::attributes();
            AttributeDictionary::types();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $before = $count();
        foreach (range(1, 20) as $i) {
            $a = CatalogueAttribute::create(['code' => "extra{$i}", 'value_type' => AttributeValueType::Varchar, 'status' => AttributeStatus::Public, 'sort' => 99]);
            $a->translations()->create(['locale' => 'ru', 'name' => "Extra {$i}"]);
            CatalogueProductType::find($this->id['t1'])->attributes()->attach($a->id, ['sort' => 50 + $i]);
        }

        $this->assertSame($before, $count());
    }

    public function test_every_value_type_has_a_word(): void
    {
        foreach (AttributeValueType::cases() as $case) {
            $this->assertNotSame('', AttributeDictionary::typeLabel($case));
        }
    }
}
