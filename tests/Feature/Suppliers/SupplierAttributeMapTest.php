<?php

namespace Tests\Feature\Suppliers;

use App\Models\User;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeTranslation;
use App\Modules\Suppliers\Enrichment\EnrichedRow;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\EditStockSyncSupplier;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ViewStockSyncRun;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\Profile\SupplierAttributeMap;
use App\Modules\Suppliers\Sync\PreviewRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-686: the profile holds «the supplier's characteristic name -> OUR attribute», and the
 * «Створити товар» window shows where each line of the offer would go. Names only: no value is written.
 */
class SupplierAttributeMapTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE_URL = 'https://prices.test/tramp.yml';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale((string) config('locales.default'));
        Cache::flush();
    }

    private function admin(): User
    {
        return User::factory()->fullAccess()->create();
    }

    private function attribute(string $code, ?string $uk): CatalogueAttribute
    {
        $attribute = CatalogueAttribute::create(['code' => $code, 'value_type' => 'varchar', 'status' => 'public']);
        if ($uk !== null) {
            CatalogueAttributeTranslation::create(['catalogue_attribute_id' => $attribute->id, 'locale' => 'uk', 'name' => $uk]);
        }

        return $attribute;
    }

    private function supplier(array $map = []): StockSyncSupplier
    {
        return StockSyncSupplier::create([
            'code' => 'tramp', 'name' => 'Tramp', 'source_type' => 'url', 'source_url' => self::PRICE_URL, 'auth_type' => 'none',
            'skip_rows' => 0,
            'column_map' => [
                'match' => 'vendor_code', 'match_target' => 'sku',
                'vendor_code' => 3, 'name' => 1, 'price' => 2, 'quantity' => 4, 'quantity_mode' => 'number',
            ],
            'brands' => ['Tramp'], 'zero_missing' => false, 'attribute_map' => $map ?: null,
        ]);
    }

    private function window(StockSyncSupplier $supplier): string
    {
        Http::fake([self::PRICE_URL => Http::response((string) file_get_contents(__DIR__.'/fixtures/tramp-offer-sample.yml'), 200)]);
        PreviewRun::of($supplier);
        $item = StockSyncItem::where('status', StockSyncItemStatus::Unmatched)->where('vendor_code', 'TRC-022')->latest('id')->firstOrFail();
        $page = Livewire::actingAs($this->admin())->test(ViewStockSyncRun::class, ['record' => $item->stock_sync_run_id])->mountTableAction('createProduct', $item);

        return strip_tags(str_replace('<br>', "\n", (string) $page->instance()->getMountedTableAction()->getModalDescription()));
    }

    public function test_a_map_is_saved_through_the_form_and_read_back_after_a_reload(): void
    {
        $this->attribute('color', 'Колір');
        $this->attribute('size', 'Розмір');
        $supplier = $this->supplier();

        Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $supplier->getRouteKey()])
            ->fillForm(['attribute_map_rows' => [
                ['param' => ' kolr ', 'attribute' => 'color'],
                ['param' => 'rozmir', 'attribute' => 'size'],
            ]])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(['kolr' => 'color', 'rozmir' => 'size'], StockSyncSupplier::findOrFail($supplier->id)->attribute_map);

        $reloaded = Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $supplier->getRouteKey()]);
        $this->assertSame(
            [['param' => 'kolr', 'attribute' => 'color'], ['param' => 'rozmir', 'attribute' => 'size']],
            array_values($reloaded->get('data.attribute_map_rows')),
        );
    }

    public function test_a_row_without_an_attribute_is_refused_and_a_repeated_name_keeps_the_first(): void
    {
        $this->attribute('color', 'Колір');
        $this->attribute('size', 'Розмір');
        $supplier = $this->supplier();
        $page = Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $supplier->getRouteKey()]);

        $page->fillForm(['attribute_map_rows' => [['param' => 'kolr', 'attribute' => null]]])->call('save')->assertHasFormErrors();

        $page->fillForm(['attribute_map_rows' => [
            ['param' => 'kolr', 'attribute' => 'color'],
            ['param' => 'kolr', 'attribute' => 'size'],
        ]])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['kolr' => 'color'], StockSyncSupplier::findOrFail($supplier->id)->attribute_map);
    }

    public function test_a_code_the_catalogue_lost_does_not_make_the_profile_unsavable(): void
    {
        $supplier = $this->supplier(['kolr' => 'deleted_code']);

        Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $supplier->getRouteKey()])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(['kolr' => 'deleted_code'], StockSyncSupplier::findOrFail($supplier->id)->attribute_map);
    }

    public function test_the_select_offers_every_attribute_by_its_name_and_code(): void
    {
        $this->attribute('color', 'Колір');
        $this->attribute('nameless', null);

        $options = SupplierAttributeMap::options();

        $this->assertSame('Колір (color)', $options['color']);
        $this->assertSame('nameless', $options['nameless'], 'an attribute with no name is offered by its code');
    }

    public function test_the_window_says_where_each_line_goes_and_what_is_skipped(): void
    {
        $this->attribute('material1', 'Матеріал');
        $this->attribute('size', 'Розмір');
        $window = $this->window($this->supplier(['rozmir' => 'size', 'material' => 'material1', 'tip' => 'gone_code']));

        $this->assertStringContainsString('rozmir: 25 мл → Розмір (size)', $window);
        $this->assertStringContainsString('material: сталь → Матеріал (material1)', $window);
        $this->assertStringContainsString('Код Розетка: 97509 → пропускається', $window);
        $this->assertStringContainsString('materialPosudy: сталь → пропускається', $window);
        $this->assertStringContainsString('tip: набір рюмок → gone_code (такого атрибута в каталозі немає)', $window);
    }

    public function test_with_no_map_every_line_is_skipped(): void
    {
        $window = $this->window($this->supplier());

        $this->assertStringContainsString('rozmir: 25 мл → пропускається', $window);
        $this->assertStringNotContainsString('Розмір (size)', $window);
    }

    public function test_the_window_writes_no_value_into_anything(): void
    {
        $this->attribute('size', 'Розмір');
        $before = [DB::table('catalogue_attribute_values')->count(), DB::table('catalogue_attribute_value_options')->count()];

        $this->window($this->supplier(['rozmir' => 'size']));

        $this->assertSame($before, [DB::table('catalogue_attribute_values')->count(), DB::table('catalogue_attribute_value_options')->count()]);
    }

    public function test_the_row_without_a_map_keeps_the_source_s_own_lines(): void
    {
        $html = (new EnrichedRow([], [['name' => 'a', 'value' => 'b']]))->windowHtml();

        $this->assertStringNotContainsString('→', $html);
    }

    public function test_the_window_escapes_a_supplier_name_and_the_label(): void
    {
        $html = (new EnrichedRow([], [['name' => '<b>x</b>', 'value' => 'v']]))->windowHtml(['<b>x</b>' => '<i>y</i>']);

        $this->assertStringNotContainsString('<b>x', $html);
        $this->assertStringNotContainsString('<i>y', $html);
    }

    public function test_the_edit_screen_opens_over_http_and_shows_the_block(): void
    {
        $this->attribute('color', 'Колір');
        $supplier = $this->supplier(['kolr' => 'color']);
        $this->actingAs($this->admin());

        $this->get(StockSyncSupplierResource::getUrl('edit', ['record' => $supplier]))
            ->assertOk()->assertSee('Мапінг характеристик')->assertSee('Додати відповідність')->assertSee('kolr');
    }
}
