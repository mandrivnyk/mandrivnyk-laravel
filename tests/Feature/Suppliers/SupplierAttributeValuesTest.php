<?php

namespace Tests\Feature\Suppliers;

use App\Models\User;
use App\Modules\Rental\Catalogue\AttributesBlockPresenter;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeTranslation;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueAttributeValueOptionTranslation;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Suppliers\Catalogue\SupplierAttributeOption;
use App\Modules\Suppliers\Catalogue\SupplierAttributeValues;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ViewStockSyncRun;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\Sync\PreviewRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-688: the characteristics the profile MAPS (P-686) are written into the draft product - each as an
 * option of our dictionary, the existing one when the normalised text agrees, a new one otherwise - and only the
 * ones the operator leaves ticked in the «Створити товар» window.
 *
 * The row is the sample offer TRC-022: `material` = «сталь», `materialPosudy` = «сталь», `rozmir` = «25 мл»,
 * `tip` = «набір рюмок».
 */
class SupplierAttributeValuesTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE_URL = 'https://prices.test/tramp.yml';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale((string) config('locales.default'));
        Storage::fake('local');
        Storage::fake('public');
        Cache::flush();
        $this->actingAs(User::factory()->fullAccess()->create());
        // The photos are not what these tests are about; the host answers nothing and the draft stays.
        Http::fake([
            self::PRICE_URL => fn () => Http::response((string) file_get_contents(__DIR__.'/fixtures/tramp-offer-sample.yml'), 200),
            '*' => Http::response('', 404),
        ]);
    }

    private function attribute(string $code, ?string $uk, bool $multiple = false, string $type = 'varchar'): CatalogueAttribute
    {
        $attribute = CatalogueAttribute::create(['code' => $code, 'value_type' => $type, 'status' => 'public', 'is_multiple' => $multiple]);
        if ($uk !== null) {
            CatalogueAttributeTranslation::create(['catalogue_attribute_id' => $attribute->id, 'locale' => 'uk', 'name' => $uk]);
        }

        return $attribute;
    }

    private function option(CatalogueAttribute $attribute, string $value, array $translations = []): CatalogueAttributeValueOption
    {
        $option = CatalogueAttributeValueOption::create(['catalogue_attribute_id' => $attribute->id, 'value' => $value, 'sort' => 0]);
        foreach ($translations as $locale => $text) {
            CatalogueAttributeValueOptionTranslation::create(['catalogue_attribute_value_option_id' => $option->id, 'locale' => $locale, 'value' => $text]);
        }

        return $option;
    }

    private function row(array $map): StockSyncItem
    {
        $supplier = StockSyncSupplier::create([
            'code' => 'tramp', 'name' => 'Tramp', 'source_type' => 'url', 'source_url' => self::PRICE_URL, 'auth_type' => 'none',
            'skip_rows' => 0,
            'column_map' => [
                'match' => 'vendor_code', 'match_target' => 'sku',
                'vendor_code' => 3, 'name' => 1, 'price' => 2, 'quantity' => 4, 'quantity_mode' => 'number',
            ],
            'brands' => ['Tramp'], 'zero_missing' => false, 'attribute_map' => $map ?: null,
        ]);
        PreviewRun::of($supplier);

        return StockSyncItem::where('status', StockSyncItemStatus::Unmatched)->where('vendor_code', 'TRC-022')->latest('id')->firstOrFail();
    }

    /** @param ?list<string> $keep  null - leave the field alone (the window's own default applies) */
    private function create(StockSyncItem $item, ?array $keep = null): Testable
    {
        $data = ['categoryId' => CatalogueCategory::firstOrCreate(['slug' => 'tents'], ['sort' => 1])->id, 'withEnrichment' => false];
        if ($keep !== null) {
            $data['keepValues'] = $keep;
        }

        return Livewire::test(ViewStockSyncRun::class, ['record' => $item->stock_sync_run_id])->callTableAction('createProduct', $item, $data);
    }

    private function window(StockSyncItem $item): Testable
    {
        return Livewire::test(ViewStockSyncRun::class, ['record' => $item->stock_sync_run_id])->mountTableAction('createProduct', $item);
    }

    /** The label of each tick of the window, by the value it ticks. @return array<string, string> */
    private function ticks(Testable $window): array
    {
        $field = $window->instance()->getMountedTableActionForm()->getFlatFields()['keepValues'];

        return array_map('strval', $field->getOptions());
    }

    private function key(StockSyncItem $item, string $name, string $value): string
    {
        return substr(sha1($name."\0".$value), 0, 12);
    }

    private function draft(): CatalogueProduct
    {
        return CatalogueProduct::query()->latest('id')->firstOrFail();
    }

    /** What the draft holds, as «attribute code => [option text, ...]». */
    private function held(CatalogueProduct $product): array
    {
        $held = [];
        foreach (CatalogueAttributeValue::where('catalogue_product_id', $product->id)->with(['attribute', 'option'])->orderBy('sort')->get() as $value) {
            $held[$value->attribute->code][] = $value->option->value;
        }

        return $held;
    }

    // --- the normalisation --------------------------------------------------------------------------------

    public function test_the_text_is_trimmed_squeezed_and_case_folded_but_diacritics_stay(): void
    {
        $this->assertSame('нержавіюча сталь', SupplierAttributeOption::normalize("  Нержавіюча \u{00A0}\t СТАЛЬ\n"));
        $this->assertSame(SupplierAttributeOption::normalize('Straße'), SupplierAttributeOption::normalize('STRASSE'), 'a full case fold, not a lower-casing');
        $this->assertNotSame(SupplierAttributeOption::normalize('Ñ'), SupplierAttributeOption::normalize('N'), 'a diacritic makes another word');
        $this->assertNotSame(SupplierAttributeOption::normalize('зелёный'), SupplierAttributeOption::normalize('зеленый'));
        $this->assertSame('', SupplierAttributeOption::normalize(" \u{00A0} "));
    }

    // --- the resolver ---------------------------------------------------------------------------------------

    public function test_a_text_that_agrees_after_normalising_finds_the_existing_option(): void
    {
        $color = $this->attribute('color', 'Колір');
        $khaki = $this->option($color, 'Khaki');
        $steel = $this->option($color, 'сталь', ['ru' => 'Нержавеющая сталь']);
        $resolver = new SupplierAttributeOption;

        $this->assertSame($khaki->id, $resolver->resolve($color, '  KHAKI ')['option']->id);
        $this->assertSame($steel->id, $resolver->resolve($color, 'нержавеющая   сталь')['option']->id, 'a translation counts too');
        $this->assertFalse($resolver->resolve($color, 'khaki')['new']);
        $this->assertSame(2, CatalogueAttributeValueOption::count());
    }

    public function test_an_unknown_text_makes_an_option_with_a_default_language_translation_and_the_next_sort(): void
    {
        $color = $this->attribute('color', 'Колір');
        $other = $this->attribute('size', 'Розмір');
        $this->option($color, 'Red')->forceFill(['sort' => 4])->save();
        $this->option($other, 'L');

        ['option' => $option, 'new' => $new] = (new SupplierAttributeOption)->resolve($color, '  Хакі  ');

        $this->assertTrue($new);
        $this->assertSame('Хакі', $option->value, 'the supplier\'s text, the ends trimmed');
        $this->assertSame(5, (int) $option->sort);
        $this->assertSame($color->id, $option->catalogue_attribute_id);
        $this->assertSame(['uk' => 'Хакі'], $option->translations()->pluck('value', 'locale')->all());
    }

    public function test_the_same_word_on_another_attribute_is_another_option(): void
    {
        $color = $this->attribute('color', 'Колір');
        $size = $this->attribute('size', 'Розмір');
        $onColor = $this->option($color, 'L');

        $onSize = (new SupplierAttributeOption)->resolve($size, 'L');

        $this->assertTrue($onSize['new']);
        $this->assertNotSame($onColor->id, $onSize['option']->id);
    }

    public function test_a_word_the_unique_key_calls_taken_is_reused_and_not_inserted(): void
    {
        $color = $this->attribute('color', 'Колір');
        $existing = $this->option($color, 'зеленый');

        // The key compares under the accent-insensitive collation; the fold above does not call these one word.
        $found = (new SupplierAttributeOption)->resolve($color, 'зелёный');

        $this->assertFalse($found['new']);
        $this->assertSame($existing->id, $found['option']->id);
        $this->assertSame(1, CatalogueAttributeValueOption::count());
    }

    public function test_a_text_longer_than_the_column_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new SupplierAttributeOption)->resolve($this->attribute('color', 'Колір'), str_repeat('я', 256));
    }

    // --- the window -----------------------------------------------------------------------------------------

    public function test_the_window_resolves_each_mapped_line_and_creates_nothing(): void
    {
        $material = $this->attribute('material1', 'Матеріал');
        $this->attribute('size', 'Розмір');
        $this->option($material, 'Сталь');
        $item = $this->row(['material' => 'material1', 'rozmir' => 'size']);
        $before = [DB::table('catalogue_attribute_values')->count(), DB::table('catalogue_attribute_value_options')->count(), DB::table('catalogue_attribute_value_option_translations')->count()];

        $ticks = $this->ticks($this->window($item));

        $this->assertSame(
            [
                $this->key($item, 'material', 'сталь') => 'сталь → Матеріал (material1) → опція «Сталь» (наявна)',
                $this->key($item, 'rozmir', '25 мл') => '25 мл → Розмір (size) → опція «25 мл» (нова)',
            ],
            $ticks,
        );
        $this->assertSame($before, [DB::table('catalogue_attribute_values')->count(), DB::table('catalogue_attribute_value_options')->count(), DB::table('catalogue_attribute_value_option_translations')->count()]);
    }

    public function test_no_mapped_line_means_no_field_and_no_values(): void
    {
        $item = $this->row([]);
        $window = $this->window($item);

        $this->assertArrayNotHasKey('keepValues', $window->instance()->getMountedTableActionForm()->getFlatFields());

        $this->create($item);
        $this->assertSame(0, CatalogueAttributeValue::count());
    }

    public function test_a_code_the_catalogue_lost_gives_no_line_and_no_value(): void
    {
        $item = $this->row(['rozmir' => 'gone_code']);

        $this->assertArrayNotHasKey('keepValues', $this->window($item)->instance()->getMountedTableActionForm()->getFlatFields());
        $this->create($item);
        $this->assertSame([], $this->held($this->draft()));
    }

    public function test_a_composite_attribute_and_a_value_over_the_column_are_shown_but_cannot_be_ticked(): void
    {
        $this->attribute('box', 'Габарити', false, '2d.dimension.length');
        $item = $this->row(['rozmir' => 'box']);

        $window = $this->window($item);
        $this->assertStringContainsString('не записується: складений атрибут не має власних значень', array_values($this->ticks($window))[0]);

        // Ticked by hand all the same (a forged request): nothing is written.
        $this->create($item, [$this->key($item, 'rozmir', '25 мл')]);
        $this->assertSame(0, CatalogueAttributeValue::count());
        $this->assertSame(0, CatalogueAttributeValueOption::count());
    }

    public function test_the_writer_itself_refuses_a_composite_attribute_and_a_value_over_the_column(): void
    {
        $this->attribute('box', 'Габарити', false, '2d.dimension.length');
        $this->attribute('size', 'Розмір');
        $item = $this->row(['rozmir' => 'box', 'material' => 'size']);
        $writer = app(SupplierAttributeValues::class);
        $lines = $writer->plan($item->supplier, [['name' => 'rozmir', 'value' => '25 мл'], ['name' => 'material', 'value' => str_repeat('я', 256)]]);

        $this->assertSame(['container', 'long'], array_column($lines, 'refused'));
        $product = CatalogueProduct::create(['catalogue_category_id' => CatalogueCategory::create(['slug' => 'c', 'sort' => 1])->id, 'slug' => 'p', 'servicing_days' => 0]);

        $this->assertSame(['written' => 0, 'options' => 0], $writer->write($product, $lines));
        $this->assertSame(0, CatalogueAttributeValueOption::count());
    }

    public function test_two_words_on_a_one_valued_attribute_are_said_and_two_on_a_multiple_one_are_not(): void
    {
        $this->attribute('one', 'Одне');
        $item = $this->row(['material' => 'one', 'tip' => 'one']);
        $this->assertCount(2, array_filter($this->ticks($this->window($item)), fn (string $label) => str_contains($label, 'атрибут одно-значний, а значень кілька')));
    }

    public function test_a_multiple_attribute_takes_several_rows(): void
    {
        $this->attribute('many', 'Багато', true);
        $item = $this->row(['material' => 'many', 'tip' => 'many']);
        $labels = $this->ticks($this->window($item));
        $this->assertCount(2, $labels);
        $this->assertSame([], array_filter($labels, fn (string $label) => str_contains($label, 'одно-значний')));

        $this->create($item);

        $this->assertSame(['many' => ['сталь', 'набір рюмок']], $this->held($this->draft()));
    }

    // --- the writing ----------------------------------------------------------------------------------------

    public function test_the_default_keeps_every_line_and_the_values_show_in_the_card_outside_the_type(): void
    {
        $material = $this->attribute('material1', 'Матеріал');
        $this->attribute('size', 'Розмір');
        $existing = $this->option($material, 'Сталь');
        $item = $this->row(['material' => 'material1', 'rozmir' => 'size']);

        $this->create($item)->assertNotified('Записано характеристик: 2 (нових опцій словника: 1)');   // keepValues not given: the field's own default is «all»

        $product = $this->draft();
        $this->assertSame(['material1' => ['Сталь'], 'size' => ['25 мл']], $this->held($product));
        $this->assertSame(1, CatalogueAttributeValueOption::where('catalogue_attribute_id', $material->id)->count(), 'the dictionary did not grow for a known word');
        $this->assertSame($existing->id, CatalogueAttributeValue::where('catalogue_attribute_id', $material->id)->value('catalogue_attribute_value_option_id'));
        $this->assertNull(CatalogueAttributeValue::where('catalogue_product_id', $product->id)->whereNotNull('catalogue_product_variant_id')->first());

        $block = AttributesBlockPresenter::build($product);
        $this->assertFalse($block['hasType']);
        $this->assertSame(['Матеріал', 'Розмір'], array_column($block['rows'], 'name'));
        $this->assertSame([true, true], array_column($block['rows'], 'outsideType'));
        $this->assertSame('25 мл', $block['rows'][1]['entries'][0]['text']);
    }

    public function test_a_line_left_out_is_not_written_and_makes_no_option(): void
    {
        $this->attribute('material1', 'Матеріал');
        $this->attribute('size', 'Розмір');
        $item = $this->row(['material' => 'material1', 'rozmir' => 'size']);

        $this->create($item, [$this->key($item, 'material', 'сталь')]);

        $this->assertSame(['material1' => ['сталь']], $this->held($this->draft()));
        $this->assertSame(0, CatalogueAttributeValueOption::where('value', '25 мл')->count());
    }

    public function test_every_line_left_out_writes_nothing(): void
    {
        $this->attribute('size', 'Розмір');
        $item = $this->row(['rozmir' => 'size']);

        $this->create($item, [])->assertNotNotified('Записано характеристик: 0 (нових опцій словника: 0)');

        $this->assertSame(0, CatalogueAttributeValue::count());
        $this->assertSame(0, CatalogueAttributeValueOption::count());
        $this->assertSame(1, CatalogueProduct::count(), 'the draft itself is made');
    }

    public function test_the_same_word_on_two_params_of_one_attribute_is_one_row(): void
    {
        $this->attribute('material1', 'Матеріал');
        $item = $this->row(['material' => 'material1', 'materialPosudy' => 'material1']);

        $this->assertCount(1, $this->ticks($this->window($item)));
        $this->create($item);

        $this->assertSame(1, CatalogueAttributeValue::count());
        $this->assertSame(1, CatalogueAttributeValueOption::count());
    }

    public function test_a_second_product_of_the_same_word_does_not_grow_the_dictionary(): void
    {
        $this->attribute('size', 'Розмір');
        $item = $this->row(['rozmir' => 'size']);
        $this->create($item);
        $this->assertSame(1, CatalogueAttributeValueOption::count());

        // Another product, another row of the same supplier, the same word.
        $product = CatalogueProduct::create(['catalogue_category_id' => CatalogueCategory::first()->id, 'slug' => 'second', 'servicing_days' => 0]);
        $lines = app(SupplierAttributeValues::class)
            ->plan($item->supplier, [['name' => 'rozmir', 'value' => ' 25  МЛ ']]);
        $result = app(SupplierAttributeValues::class)->write($product, $lines);

        $this->assertSame(['written' => 1, 'options' => 0], $result);
        $this->assertSame(1, CatalogueAttributeValueOption::count());
        $this->assertSame(2, CatalogueAttributeValue::count());
    }

    public function test_writing_twice_into_one_product_does_not_duplicate_the_row(): void
    {
        $this->attribute('size', 'Розмір');
        $item = $this->row(['rozmir' => 'size']);
        $this->create($item);
        $product = $this->draft();
        $writer = app(SupplierAttributeValues::class);

        $result = $writer->write($product, $writer->plan($item->supplier, [['name' => 'rozmir', 'value' => '25 мл']]));

        $this->assertSame(['written' => 0, 'options' => 0], $result);
        $this->assertSame(1, CatalogueAttributeValue::count());
    }

    public function test_the_values_are_written_whatever_the_photo_toggle_says(): void
    {
        $this->attribute('size', 'Розмір');
        $item = $this->row(['rozmir' => 'size']);

        $this->create($item);   // withEnrichment is false in create()

        $this->assertSame(['size' => ['25 мл']], $this->held($this->draft()));
    }

    public function test_the_run_screen_opens_over_http_with_a_map(): void
    {
        $this->attribute('size', 'Розмір');
        $item = $this->row(['rozmir' => 'size']);

        $this->get(StockSyncSupplierResource::getUrl('run', ['record' => $item->stock_sync_run_id]))
            ->assertOk()->assertSee('TRC-022');
    }
}
