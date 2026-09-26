<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantSupplierStock;
use App\Modules\Rental\Models\CatalogueVariantTranslation;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * docs/tasks/P-18-variants-block.md, docs/architecture/admin-catalogue.md
 * §15, ADR 0021: the read-only variants block on the catalogue product's
 * admin card. Every assertion here goes through a real HTTP request
 * (`$this->get(...)`), same reasoning as `AdminAccessTest` (ADR 0018) — this
 * is the screen a person actually opens, not just its Livewire component.
 */
class CatalogueProductVariantsBlockTest extends TestCase
{
    use RefreshDatabase;

    private function makeProduct(array $overrides = []): CatalogueProduct
    {
        static $n = 0;
        $n++;

        $category = CatalogueCategory::create(['sort' => $n, 'is_active' => true]);

        return CatalogueProduct::create(array_merge([
            'catalogue_category_id' => $category->id,
            'slug' => "product-{$n}",
            'status' => 'enabled',
            'max_quantity' => 5,
            'servicing_days' => 1,
        ], $overrides));
    }

    private function makeVariant(CatalogueProduct $product, VariantCondition $condition, array $overrides = []): CatalogueProductVariant
    {
        return CatalogueProductVariant::create(array_merge([
            'catalogue_product_id' => $product->id,
            'condition' => $condition,
        ], $overrides));
    }

    private function makeImage(CatalogueProduct $product): CatalogueImage
    {
        static $n = 0;
        $n++;

        return CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => "catalogue/{$product->id}/photo-{$n}.jpg",
            'original_filename' => "photo-{$n}.jpg",
            'ext' => 'jpg',
            'width' => 2000,
            'height' => 1500,
            'size' => 123456,
            'sort' => 0,
        ]);
    }

    private function editUrl(CatalogueProduct $product): string
    {
        return EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]);
    }

    public function test_a_product_with_both_conditions_shows_both_groups_used_first(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::Used, ['article' => 'DENALI-BU', 'price' => 3800]);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'DENALI-NEW', 'price' => 5420]);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('Б/в', $html);
        $this->assertStringContainsString('Нові', $html);
        $this->assertStringContainsString('DENALI-BU', $html);
        $this->assertStringContainsString('DENALI-NEW', $html);
        $this->assertTrue(
            strpos($html, 'DENALI-BU') < strpos($html, 'DENALI-NEW'),
            'the б/в group must render before the new group'
        );
    }

    public function test_a_product_with_only_used_variants_shows_the_new_group_as_explicitly_empty(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::Used, ['article' => 'ONLY-USED']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('ONLY-USED', $html);
        $this->assertStringContainsString('Нових варіантів немає.', $html);
    }

    public function test_a_product_with_only_new_variants_shows_the_used_group_as_explicitly_empty(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::New, ['article' => 'ONLY-NEW']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('ONLY-NEW', $html);
        $this->assertStringContainsString('Б/в-варіантів немає.', $html);
    }

    public function test_a_product_with_no_variants_at_all_opens_and_explains_the_emptiness(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('немає жодного варіанта каталогу', $html);
    }

    public function test_a_variant_without_a_barcode_shows_a_dash_not_a_blank_cell(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::New, ['article' => 'NO-BARCODE', 'barcode' => null]);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();

        $this->assertMatchesRegularExpression(
            '/NO-BARCODE.*?<\/td>\s*<td>—<\/td>/s',
            $response->getContent(),
            'a missing barcode must render as a dash right after the article cell'
        );
    }

    public function test_a_variant_with_no_own_images_falls_back_to_the_product_gallery(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $productImage = $this->makeImage($product);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'NO-OWN-IMAGES']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $this->assertStringContainsString($productImage->path, $response->getContent());
    }

    public function test_a_variant_with_its_own_images_shows_only_those_not_the_full_product_gallery(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $productOnlyImage = $this->makeImage($product);
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'HAS-OWN-IMAGES']);
        $ownImage = $this->makeImage($product);
        $variant->images()->attach($ownImage->id, ['sort' => 0]);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString($ownImage->path, $html);
        $this->assertStringNotContainsString($productOnlyImage->path, $html);
    }

    public function test_supplier_stock_quantities_are_shown_by_supplier_name(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'WITH-STOCK']);
        $supplier = Supplier::create(['code' => 'gorgany', 'name' => 'Gorgany', 'is_active' => true]);
        CatalogueVariantSupplierStock::create([
            'catalogue_product_variant_id' => $variant->id,
            'supplier_id' => $supplier->id,
            'quantity' => 4,
        ]);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $this->assertStringContainsString('Gorgany: 4', $response->getContent());
    }

    public function test_a_variant_name_is_composed_from_its_russian_translation_falling_back_to_ukrainian(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'COLOURED']);
        CatalogueVariantTranslation::create(['catalogue_product_variant_id' => $variant->id, 'locale' => 'ru', 'name' => 'Хаки, новый']);
        CatalogueVariantTranslation::create(['catalogue_product_variant_id' => $variant->id, 'locale' => 'uk', 'name' => 'Хакі, новий']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $this->assertStringContainsString('Хаки, новый', $response->getContent());
    }

    /**
     * P-18, "Готово, коли": query count must not grow with the number of
     * variants (up to seventeen new variants on the real data) or images.
     * Prints both counts in the port report.
     */
    public function test_the_number_of_queries_does_not_depend_on_the_number_of_variants_or_images(): void
    {
        $user = User::factory()->staff()->create();

        $small = $this->makeProduct();
        $this->makeFullyLoadedVariant($small, VariantCondition::Used);

        $large = $this->makeProduct();
        $this->makeFullyLoadedVariant($large, VariantCondition::Used);
        for ($i = 0; $i < 17; $i++) {
            $this->makeFullyLoadedVariant($large, VariantCondition::New);
        }

        Storage::fake('public');

        $smallCount = $this->countQueriesFor(fn () => $this->actingAs($user)->get($this->editUrl($small))->assertOk());
        $largeCount = $this->countQueriesFor(fn () => $this->actingAs($user)->get($this->editUrl($large))->assertOk());

        $this->assertGreaterThan(0, $smallCount);
        $this->assertSame(
            $smallCount,
            $largeCount,
            "query count must not grow with variant/image count (small: {$smallCount}, large: {$largeCount})"
        );
    }

    private function makeFullyLoadedVariant(CatalogueProduct $product, VariantCondition $condition): CatalogueProductVariant
    {
        static $supplier;
        $supplier ??= Supplier::create(['code' => 'own', 'name' => 'Власний склад', 'is_active' => true]);

        $variant = $this->makeVariant($product, $condition, [
            'article' => 'ART-'.uniqid(),
            'barcode' => '1234567890',
            'price' => 1000,
        ]);
        CatalogueVariantTranslation::create(['catalogue_product_variant_id' => $variant->id, 'locale' => 'ru', 'name' => 'Варіант']);
        CatalogueVariantSupplierStock::create([
            'catalogue_product_variant_id' => $variant->id,
            'supplier_id' => $supplier->id,
            'quantity' => 2,
        ]);
        $image = $this->makeImage($product);
        $variant->images()->attach($image->id, ['sort' => 0]);

        return $variant;
    }

    private function countQueriesFor(callable $callback): int
    {
        $queries = 0;

        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $callback();

        return $queries;
    }
}
