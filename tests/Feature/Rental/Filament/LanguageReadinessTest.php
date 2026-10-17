<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Catalogue\LanguageReadiness;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-302: the language gaps as numbers on the product list, and the guard that
 * fails on a nameless ACTIVE record but not on a missing summary or description.
 */
class LanguageReadinessTest extends TestCase
{
    use RefreshDatabase;

    private int $legacy = 100;

    private function product(string $slug, bool $published, array $uk = [], array $ru = []): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1, 'is_published' => $published, 'legacy_id' => $this->legacy++]);
        foreach (['uk' => $uk, 'ru' => $ru] as $locale => $fields) {
            if ($fields !== null && $fields !== []) {
                CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => $locale] + $fields);
            }
        }

        return $p;
    }

    private function category(string $slug, bool $active, array $uk = [], array $ru = []): CatalogueCategory
    {
        $c = CatalogueCategory::create(['slug' => $slug, 'is_active' => $active, 'sort' => 0]);
        foreach (['uk' => $uk, 'ru' => $ru] as $locale => $fields) {
            if ($fields !== []) {
                CatalogueCategoryTranslation::create(['catalogue_category_id' => $c->id, 'locale' => $locale] + $fields);
            }
        }

        return $c;
    }

    public function test_the_counts_treat_a_missing_row_a_null_and_a_blank_as_the_same_lack_and_keep_unpublished_apart(): void
    {
        $this->product('full', true, ['name' => 'А', 'summary' => 'к', 'description' => 'о'], ['name' => 'Б', 'summary' => 'к', 'description' => 'о']);
        $this->product('no-uk-row', true, [], ['name' => 'Б', 'summary' => 'к', 'description' => 'о']);
        $this->product('blank', true, ['name' => 'А', 'summary' => '   ', 'description' => null], ['name' => 'Б']);
        $this->product('hidden', false, [], ['name' => 'Б']);

        $r = LanguageReadiness::report()['products'];

        $this->assertSame(3, $r['active']['total']);
        $this->assertSame(1, $r['active']['counts']['name']['uk']);
        $this->assertSame(0, $r['active']['counts']['name']['ru']);
        $this->assertSame(2, $r['active']['counts']['summary']['uk']);
        $this->assertSame(1, $r['active']['counts']['summary']['ru']);
        $this->assertSame(2, $r['active']['counts']['description']['uk']);
        $this->assertSame(1, $r['active']['counts']['description']['ru']);
        $this->assertSame(1, $r['inactive']['total']);
        $this->assertSame(1, $r['inactive']['counts']['name']['uk'], 'the unpublished one is counted apart, not mixed in');
        $this->assertSame(['no-uk-row'], $r['active']['nameless']->pluck('slug')->all());
    }

    public function test_categories_are_counted_by_the_active_flag(): void
    {
        $this->category('on', true, ['name' => 'А'], ['name' => 'Б', 'description' => 'о']);
        $this->category('off', false, [], []);

        $c = LanguageReadiness::report()['categories'];
        $this->assertSame(1, $c['active']['total']);
        $this->assertSame(0, $c['active']['counts']['name']['uk']);
        $this->assertSame(1, $c['active']['counts']['description']['uk']);
        $this->assertSame(0, $c['active']['counts']['description']['ru']);
        $this->assertSame(1, $c['inactive']['counts']['name']['ru']);
    }

    public function test_the_window_on_the_product_list_names_the_nameless_with_slug(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $p = $this->product('ballon-test', true, [], ['name' => 'Б']);
        $this->product('hidden-test', false, [], ['name' => 'Б']);

        $this->get(CatalogueProductResource::getUrl('index'))->assertOk()->assertSee('Мовна готовність');

        $html = Livewire::test(ListCatalogueProducts::class)
            ->mountAction('languageReadiness')
            ->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('data-language-readiness', $html);
        $this->assertStringContainsString("товар {$p->legacy_id}", $html);
        $this->assertStringContainsString('ballon-test', $html);
        $this->assertStringContainsString('Неопубліковані товари', $html);
        $this->assertStringNotContainsString('seo_title', $html);
    }

    public function test_the_guard_fails_on_an_active_product_without_a_name_in_either_language(): void
    {
        $this->product('ok', true, ['name' => 'А'], ['name' => 'Б']);
        $this->artisan('rental:catalogue:language-guard')->assertSuccessful();

        $this->product('no-ru', true, ['name' => 'А'], ['name' => '', 'summary' => 'x']);
        $this->artisan('rental:catalogue:language-guard')->assertFailed();
    }

    public function test_the_guard_fails_on_an_active_category_without_a_name(): void
    {
        $this->category('c', true, ['name' => 'А'], ['name' => '  ']);
        $this->artisan('rental:catalogue:language-guard')->assertFailed();
    }

    public function test_the_guard_does_not_fail_on_a_missing_summary_description_or_on_the_inactive(): void
    {
        $this->product('names-only', true, ['name' => 'А'], ['name' => 'Б']);
        $this->product('hidden', false, [], []);
        $this->category('c', true, ['name' => 'А'], ['name' => 'Б']);
        $this->category('c-off', false, [], []);

        $this->artisan('rental:catalogue:language-guard')->assertSuccessful();
    }
}
