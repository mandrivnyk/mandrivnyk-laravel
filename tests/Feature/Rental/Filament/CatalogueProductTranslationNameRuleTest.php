<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * docs/tasks/P-116-product-required-with.md: the `required_with` on the
 * product name pointed at `translations.*` while Filament validates state
 * under `data.`, so it never fired and a filled summary without a name went
 * to the database as `name = NULL` (a 500). These tests walk the form, not
 * the text of the rule.
 */
class CatalogueProductTranslationNameRuleTest extends TestCase
{
    use RefreshDatabase;

    private const FIELDS = ['summary', 'description', 'extra_info', 'seo_title', 'seo_description'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    private function createData(array $translations, string $slug): array
    {
        return [
            'slug' => $slug,
            'is_rentable' => true,
            'servicing_days' => 1,
            'translations' => $translations,
            'tariff' => ['currency' => 'UAH', 'price_next' => 60, 'tier_count' => 14],
        ];
    }

    public static function fieldsAndLocales(): array
    {
        $cases = [];
        foreach (['uk', 'ru'] as $locale) {
            foreach (self::FIELDS as $field) {
                $cases["{$locale}.{$field}"] = [$locale, $field];
            }
        }

        return $cases;
    }

    #[DataProvider('fieldsAndLocales')]
    public function test_creating_with_any_field_of_a_language_but_no_name_is_refused_in_the_form(string $locale, string $field): void
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm($this->createData([$locale => [$field => 'щось']], "req-{$locale}-{$field}"))
            ->call('create')
            ->assertHasFormErrors(["translations.{$locale}.name"]);

        $this->assertSame(0, CatalogueProduct::where('slug', "req-{$locale}-{$field}")->count());
        $this->assertSame(0, CatalogueProductTranslation::count());
    }

    #[DataProvider('fieldsAndLocales')]
    public function test_clearing_the_name_of_a_filled_language_is_refused_and_the_row_is_untouched(string $locale, string $field): void
    {
        $product = CatalogueProduct::create(['slug' => "edit-{$locale}-{$field}", 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => $locale, 'name' => 'Палатка']);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['translations' => [$locale => ['name' => '', $field => 'щось']]])
            ->call('save')
            ->assertHasFormErrors(["translations.{$locale}.name"]);

        $row = CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', $locale)->sole();
        $this->assertSame('Палатка', $row->name);
        $this->assertNull(CatalogueProductTranslation::whereNull('name')->first());
    }

    public function test_a_language_with_no_filled_field_needs_no_name_and_creates_no_row(): void
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm($this->createData([
                'ru' => ['name' => 'Палатка'],
                'uk' => ['name' => '', 'summary' => '', 'description' => '', 'extra_info' => '', 'seo_title' => '', 'seo_description' => ''],
            ], 'empty-uk'))
            ->call('create')
            ->assertHasNoFormErrors();

        $product = CatalogueProduct::where('slug', 'empty-uk')->firstOrFail();
        $this->assertSame(['ru'], CatalogueProductTranslation::where('catalogue_product_id', $product->id)->pluck('locale')->all());
        $this->assertNull(CatalogueProductTranslation::whereNull('name')->first());
    }

    public function test_a_filled_name_with_any_other_field_still_saves(): void
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm($this->createData(['uk' => ['name' => 'Намет', 'summary' => 'Анонс']], 'ok-uk'))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('Анонс', CatalogueProductTranslation::where('locale', 'uk')->value('summary'));
    }
}
