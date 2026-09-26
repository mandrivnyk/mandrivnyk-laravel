<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Images\ImageDerivativeService;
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

    /**
     * Puts the 160px derivative on the faked `public` disk, because P-19's
     * fallback (`VariantsBlockPresenter::thumbnail()`) reads the real disk:
     * no file, no derivative `src`. Call it in tests that are about the
     * derivative being used; leave it out to exercise the fallback.
     */
    private function putDerivativeFor(CatalogueImage $image, int $width = 160): string
    {
        $path = (new ImageDerivativeService)->derivativePath($image->path, $width, 'jpeg');
        Storage::disk('public')->put($path, 'not-a-real-jpeg');

        return $path;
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
        $this->putDerivativeFor($productImage);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'NO-OWN-IMAGES']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        // P-19: the thumbnail's `src` is the narrowest derivative, not the
        // original file — see VariantsBlockPresenter::thumbnailSrc().
        $derivativePath = (new ImageDerivativeService)->derivativePath($productImage->path, 160, 'jpeg');
        $this->assertStringContainsString($derivativePath, $response->getContent());
    }

    public function test_a_variant_with_its_own_images_shows_only_those_not_the_full_product_gallery(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $productOnlyImage = $this->makeImage($product);
        $this->putDerivativeFor($productOnlyImage);
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'HAS-OWN-IMAGES']);
        $ownImage = $this->makeImage($product);
        $this->putDerivativeFor($ownImage);
        $variant->images()->attach($ownImage->id, ['sort' => 0]);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        // P-19: compare derivative paths, not the originals — see the note
        // in the previous test.
        $derivatives = new ImageDerivativeService;
        $this->assertStringContainsString($derivatives->derivativePath($ownImage->path, 160, 'jpeg'), $html);
        $this->assertStringNotContainsString($derivatives->derivativePath($productOnlyImage->path, 160, 'jpeg'), $html);
    }

    /**
     * P-19 (docs/tasks/P-19-variants-block-polish.md): the thumbnail `src`
     * is the narrowest derivative that fits the image, with explicit
     * `width`/`height` from that same derivative — not the original file's
     * own dimensions.
     */
    public function test_thumbnail_uses_the_narrowest_derivative_with_matching_dimensions(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $image = CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => "catalogue/{$product->id}/wide.jpg",
            'original_filename' => 'wide.jpg',
            'ext' => 'jpg',
            'width' => 2000,
            'height' => 1500,
            'size' => 123456,
            'sort' => 0,
        ]);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'WIDE-IMAGE']);
        $product->images()->save($image);
        $this->putDerivativeFor($image);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        $derivativePath = (new ImageDerivativeService)->derivativePath($image->path, 160, 'jpeg');
        $this->assertStringContainsString($derivativePath, $html);
        $this->assertStringNotContainsString('src="'.Storage::disk('public')->url($image->path).'"', $html);
        $this->assertStringContainsString('width="160"', $html);
        $this->assertStringContainsString('height="120"', $html);
    }

    /**
     * P-19's headline finding: `Storage::disk('public')->url()` used to
     * build an absolute address on `APP_URL`, which names a host the
     * browser opening the admin on a different host cannot resolve. The
     * disk's own `url` config is root-relative now (`config/filesystems.php`)
     * — this asserts the block's own `src` never regresses back to an
     * absolute one, independent of that config staying correct.
     */
    public function test_thumbnail_src_is_root_relative_not_an_absolute_url(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->makeImage($product);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'ROOT-RELATIVE']);
        $product->refresh();

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        // Scoped to this block's own thumbnails: the page as a whole
        // legitimately has other absolute URLs (fonts, Livewire/Alpine
        // assets) this card has no business asserting on.
        preg_match_all('/<img\b[^>]*class="fi-rental-catalogue-variants__thumb"[^>]*>/', $html, $matches);
        $this->assertNotEmpty($matches[0], 'expected at least one thumbnail <img> in the response');
        foreach ($matches[0] as $img) {
            $this->assertStringNotContainsString('src="http', $img);
            $this->assertStringContainsString('src="/storage/', $img);
        }
    }

    /**
     * P-19: `alt` must never leak `original_filename` — legacy mangled a
     * good few of those into runs of underscores, and even the clean ones
     * are not what a screen reader user needs. It is composed from the
     * product's and variant's own translated names instead.
     */
    public function test_thumbnail_alt_has_no_file_name_but_has_product_and_variant_names(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $product->translations()->create(['locale' => 'ru', 'name' => 'Палатка Denali 4']);
        $image = CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => "catalogue/{$product->id}/Б_У_1_freeride_11.jpg",
            'original_filename' => 'Б_У_1_freeride_11.jpg',
            'ext' => 'jpg',
            'width' => 2000,
            'height' => 1500,
            'size' => 123456,
            'sort' => 0,
        ]);
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'ALT-TEST']);
        CatalogueVariantTranslation::create(['catalogue_product_variant_id' => $variant->id, 'locale' => 'ru', 'name' => 'Хакі, новий']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        // The file name legitimately appears in `src` — the derivative
        // path is named after the original (ImageDerivativeService). Only
        // `alt` must never carry it.
        $this->assertStringContainsString('alt="Палатка Denali 4, Хакі, новий"', $html);
        preg_match('/alt="([^"]*)"/u', $html, $altMatch);
        $this->assertStringNotContainsString('freeride', $altMatch[1] ?? '');
    }

    /**
     * P-19: images beyond `VariantsBlockPresenter::THUMBNAIL_LIMIT` collapse
     * into a "ще N" count instead of stretching the row — product 8's real
     * 28 images was the case that surfaced this.
     */
    public function test_images_beyond_the_limit_collapse_into_a_count(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'MANY-IMAGES']);
        for ($i = 0; $i < VariantsBlockPresenter::THUMBNAIL_LIMIT + 3; $i++) {
            $this->putDerivativeFor($this->makeImage($product));
        }

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        // Derived from the constant, not repeated as a literal: P-19's review
        // moved it from 6 to 8, and a hard-coded count would have had to be
        // guessed at again.
        $this->assertSame(
            VariantsBlockPresenter::THUMBNAIL_LIMIT,
            substr_count($html, 'fi-rental-catalogue-variants__thumb"')
        );
        $this->assertStringContainsString('ще 3', $html);
    }

    /**
     * P-19: the "Варіант" column is a dash when the variant's own name adds
     * nothing beyond the state already said by the group heading — the
     * card's own example, "Б/У" inside the "Б/в" group.
     */
    public function test_variant_column_is_a_dash_when_the_name_only_repeats_the_state(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::Used, ['article' => 'BARE-STATE']);
        CatalogueVariantTranslation::create(['catalogue_product_variant_id' => $variant->id, 'locale' => 'ru', 'name' => 'Б/У']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $row = $this->rowFor($response->getContent(), 'BARE-STATE');
        $this->assertStringContainsString('BARE-STATE', $row);
        $this->assertStringNotContainsString('Б/У', $row);
        $this->assertStringContainsString('<td class="fi-rental-catalogue-variants__cell--name">—</td>', $row);
    }

    private function rowFor(string $html, string $needle): string
    {
        $start = strrpos(substr($html, 0, strpos($html, $needle)), '<tr>');
        $end = strpos($html, '</tr>', strpos($html, $needle));

        return substr($html, $start, $end - $start);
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

    /**
     * P-19, "Рішення після ревʼю" point 3: the reconciler asks whether
     * derivatives exist in *some* width, this screen asks for the narrowest
     * one, and a broken thumbnail fell through that gap while the
     * reconciliation stayed green. With the derivative missing from disk the
     * `<img>` falls back to the original file, at the original's own
     * dimensions — heavy, but a photo rather than a broken image. (E-10 is
     * what makes the reconciler notice the gap.)
     */
    public function test_a_thumbnail_falls_back_to_the_original_when_the_derivative_is_missing(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $image = $this->makeImage($product);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'NO-DERIVATIVE']);

        // Deliberately no putDerivativeFor(): the derivative named by
        // ImageDerivativeService is absent from the disk.
        $derivativePath = (new ImageDerivativeService)->derivativePath($image->path, 160, 'jpeg');
        $this->assertFalse(Storage::disk('public')->exists($derivativePath), 'fixture must not have the derivative');

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('src="'.Storage::disk('public')->url($image->path).'"', $html);
        $this->assertStringNotContainsString($derivativePath, $html);
        // The original's own dimensions, so the row still does not jump.
        $this->assertStringContainsString('width="2000"', $html);
        $this->assertStringContainsString('height="1500"', $html);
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
