<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Pages\RentalCatalogue;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Filament\Support\ProductPriceColumn;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-78-price-column.md: the "Ціна" column of both product lists is
 * one definition (ProductPriceColumn), shown in whole hryvnias, with the empty
 * text wrapped and smaller. Every HTML assertion goes through a real request.
 */
class ProductPriceColumnTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    /** @return array<string, string> screen name => URL */
    private function screens(): array
    {
        return [
            'Товари' => CatalogueProductResource::getUrl('index'),
            'Каталог' => RentalCatalogue::getUrl(),
        ];
    }

    private function product(string $slug, ?string $price, VariantCondition $condition = VariantCondition::New): CatalogueProduct
    {
        $product = CatalogueProduct::create([
            'slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1,
        ]);
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => $condition, 'price' => $price,
        ]);

        return $product;
    }

    private function html(string $url): string
    {
        return $this->actingAs(User::factory()->staff()->create())->get($url)->assertOk()->getContent();
    }

    public function test_both_lists_show_whole_hryvnias_without_code_comma_or_kopecks(): void
    {
        $this->product('kop', '1200.49');
        $this->product('big', '12250.00');
        $this->product('none', null, VariantCondition::Used);

        foreach ($this->screens() as $screen => $url) {
            $html = $this->html($url);

            $this->assertStringContainsString('1 200 грн', $html, "{$screen}: 1200.49 is shown as whole hryvnias");
            $this->assertStringContainsString('12 250 грн', $html, "{$screen}: thousands separated by a space");
            // P-457: `UAH` used to be looked for in the WHOLE page, and the page carries RANDOM Livewire
            // component ids - on 2026-10-25 one came out `UAHGK4OezE2oO1vA7eDH` and turned this red in a
            // run that had nothing to do with money. The rule (P-78) is about a code NEXT TO a price, and
            // that is what is asked for now; the two exact strings above already hold the format itself.
            $this->assertDoesNotMatchRegularExpression('/\d\s*UAH|UAH\s*\d/u', $html, "{$screen}: no currency code by a price");
            $this->assertStringNotContainsString(',00', $html, "{$screen}: no kopecks");
            $this->assertDoesNotMatchRegularExpression('/\d[,.]\d{2}\s*грн/u', $html, "{$screen}: no kopecks before грн");
        }
    }

    /** Both sides of the rule, as in cead2f9: the display drops the kopecks, the database keeps them. */
    public function test_the_display_drops_kopecks_and_the_stored_value_keeps_them(): void
    {
        $product = $this->product('kop', '1200.49');

        foreach ($this->screens() as $screen => $url) {
            $this->assertStringContainsString('1 200 грн', $this->html($url), $screen);
        }

        $this->assertSame('1200.49', $product->variants()->value('price'), 'the stored value keeps its kopecks');
        $this->assertSame('1200.49', CatalogueProduct::find($product->id)->price, 'and so does the product price');
    }

    public function test_the_empty_text_wraps_smaller_and_is_not_shortened_on_both_lists(): void
    {
        $this->product('none', null, VariantCondition::Used);

        foreach ($this->screens() as $screen => $url) {
            $this->assertStringContainsString(
                '<span class="'.ProductPriceColumn::EMPTY_CLASS.'">— немає варіантів або в б/в-варіанта немає ціни —</span>',
                $this->html($url),
                "{$screen}: the full text, in the wrapping class"
            );
        }

        $css = file_get_contents(resource_path('css/filament/rental/catalogue-variants.css'));
        preg_match('/\.'.preg_quote(ProductPriceColumn::EMPTY_CLASS).'\s*\{([^}]*)\}/', $css, $rule);

        $this->assertNotEmpty($rule, 'the class is defined in the registered admin stylesheet');
        $this->assertStringContainsString('white-space: normal', $rule[1], 'wraps');
        $this->assertStringContainsString('font-size: 0.75rem', $rule[1], 'smaller than the 0.875rem of a table cell');
        $this->assertMatchesRegularExpression('/width:\s*7rem/', $rule[1], 'boxed, so the text does not set the column width');
        $this->assertDoesNotMatchRegularExpression('/white-space:\s*nowrap/', $rule[1]);
        $this->assertFileEquals(resource_path('css/filament/rental/catalogue-variants.css'), public_path('css/app/rental-catalogue-variants.css'), 'published');
    }

    /**
     * The one definition: both screens' columns come out of ProductPriceColumn
     * and behave identically, so a change to it is a change on both screens —
     * the assertions above fail on both the moment it changes.
     */
    public function test_both_screens_take_the_column_from_the_single_definition(): void
    {
        foreach ([CatalogueProductResource::class => 'resource', RentalCatalogue::class => 'page'] as $class => $label) {
            $source = file_get_contents((new \ReflectionClass($class))->getFileName());

            $this->assertStringContainsString('ProductPriceColumn::make()', $source, $label);
            $this->assertStringNotContainsString("TextColumn::make('price')", $source, "{$label}: no second definition");
            $this->assertStringNotContainsString('->money(', $source, $label);
            $this->assertStringNotContainsString('priceSortSubquery', $source, "{$label}: the sort lives in the definition");
        }

        $this->product('a', '3000.00');
        $this->actingAs(User::factory()->staff()->create());

        $columns = [
            Livewire::test(ListCatalogueProducts::class)->instance()->getTable()->getColumn('price'),
            Livewire::test(RentalCatalogue::class)->instance()->getTable()->getColumn('price'),
        ];
        $reference = ProductPriceColumn::make();

        foreach ($columns as $column) {
            $this->assertInstanceOf(TextColumn::class, $column);
            $this->assertTrue($column->isSortable());
            $this->assertSame($reference->getLabel(), $column->getLabel());
            $this->assertSame((string) $reference->getPlaceholder(), (string) $column->getPlaceholder());
            $this->assertSame(ProductPriceColumn::format('3000.00'), (string) $column->formatState('3000.00'));
            $this->assertSame('3 000 грн', (string) $column->formatState('3000.00'));
        }
    }
}
