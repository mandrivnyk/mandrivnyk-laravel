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
            'is_rentable' => true,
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

    /**
     * CLAUDE.md, owner's rule of 2026-10-02: money is shown in whole
     * hryvnias. The block kept two decimals until P-64 put a kopeck-free
     * sentence right above the same table, so one screen said it both ways.
     * The stored decimal is untouched — this is about the rendering only.
     */
    public function test_the_variant_price_is_shown_without_kopecks(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::Used, ['article' => 'KOP-BU', 'price' => '8600.49']);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'KOP-NEW', 'price' => '12250.00']);

        $html = $this->actingAs($user)->get($this->editUrl($product))->getContent();

        $this->assertStringContainsString('8 600 грн', $html);
        $this->assertStringContainsString('12 250 грн', $html);
        $this->assertDoesNotMatchRegularExpression('/\d,\d{2}\s*грн/u', $html, 'no price on this screen carries kopecks');

        $this->assertSame('8600.49', $product->variants()->where('article', 'KOP-BU')->value('price'), 'the stored value keeps its kopecks');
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
            // `<td[^>]*>`: the cell carries P-20's `--atomic` class now, and
            // the assertion is about the dash following the article cell,
            // not about which classes that cell happens to have.
            '/NO-BARCODE.*?<\/td>\s*<td[^>]*>—<\/td>/s',
            $response->getContent(),
            'a missing barcode must render as a dash right after the article cell'
        );
    }

    /**
     * P-20 (docs/tasks/P-20-variants-block-layout.md): a variant without an
     * own set no longer copies the product's gallery into its row (that was
     * the bug — 648 of 664 variants repeating the same photos once per
     * variant, measured 2026-09-26). It shows a muted placeholder naming
     * where the photo actually lives instead; the gallery itself renders
     * exactly once, in the separate "Зображення" section — asserted here by
     * checking the derivative appears exactly once on the whole page.
     *
     * Was `test_a_variant_with_no_own_images_falls_back_to_the_product_gallery`,
     * which asserted the opposite of what this card asks for — its
     * assertion (`$derivativePath` present somewhere on the page) still
     * technically passes with the fallback moved to the "Зображення"
     * section, so it would have kept the old name over new, wrong,
     * behaviour without anyone noticing.
     */
    public function test_a_variant_with_no_own_images_shows_a_muted_placeholder_and_the_gallery_is_shown_once(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $productImage = $this->makeImage($product);
        $this->putDerivativeFor($productImage);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'NO-OWN-IMAGES']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        $row = $this->rowFor($html, 'NO-OWN-IMAGES');
        $this->assertStringContainsString('як у товару', $row);

        $derivativePath = (new ImageDerivativeService)->derivativePath($productImage->path, 160, 'jpeg');
        $this->assertSame(
            1,
            substr_count($html, $derivativePath),
            'the product gallery image must appear exactly once on the page (in "Зображення"), not per variant row'
        );
    }

    /**
     * P-20: the row's image cell reads the variant's own `images()`
     * relation directly now, not `displayImages()`'s fallback — was
     * `test_a_variant_with_its_own_images_shows_only_those_not_the_full_product_gallery`.
     * The behaviour asserted (own image in the row, product-only image not
     * in the row) is unchanged; what changed is that the product-only image
     * now also appears elsewhere on the page (the new "Зображення" section),
     * so the assertions are scoped to the variant's own `<tr>` rather than
     * the whole page — the old, page-wide `assertStringNotContainsString`
     * would fail against that section for reasons that have nothing to do
     * with what this test is actually about.
     */
    public function test_a_variant_with_its_own_images_shows_only_those_in_its_row_not_the_full_product_gallery(): void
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
        $row = $this->rowFor($html, 'HAS-OWN-IMAGES');
        // P-19: compare derivative paths, not the originals — see the note
        // in the previous test.
        $derivatives = new ImageDerivativeService;
        $this->assertStringContainsString($derivatives->derivativePath($ownImage->path, 160, 'jpeg'), $row);
        $this->assertStringNotContainsString($derivatives->derivativePath($productOnlyImage->path, 160, 'jpeg'), $row);
    }

    /**
     * P-20: the product's gallery — every image on `$product->images`,
     * regardless of what any variant picked for itself — renders once, in
     * the "Зображення" section, independent of how many variants the
     * product has.
     */
    public function test_the_images_section_shows_the_product_gallery_once_regardless_of_variant_count(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $image = $this->makeImage($product);
        $this->putDerivativeFor($image);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'GALLERY-NEW-1']);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'GALLERY-NEW-2']);
        $this->makeVariant($product, VariantCondition::Used, ['article' => 'GALLERY-USED']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('Зображення', $html);
        $derivativePath = (new ImageDerivativeService)->derivativePath($image->path, 160, 'jpeg');
        $this->assertSame(1, substr_count($html, $derivativePath), 'the gallery must render once, not per variant');
    }

    /**
     * P-22 (docs/tasks/P-22-gallery-full-width.md): the "Зображення" section
     * spans the full width of the page, the same way "Варіанти" already
     * does (P-20) — before this, the two sections sat side by side and
     * "Зображення" was squeezed into half the page with empty space beside
     * it. Both sections get `columnSpanFull()`, which Filament renders as
     * `--col-span-default: 1 / -1` in the wrapping element's inline style
     * (`ComponentAttributeBag::gridColumn()`) — asserted by counting that
     * marker rather than by a CSS class, since the class list Filament
     * emits for a `default`-breakpoint span is an empty string (the
     * breakpoint itself carries no prefix).
     */
    public function test_the_images_section_spans_the_full_width_like_variants(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::New, ['article' => 'FULL-WIDTH']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertSame(
            2,
            substr_count($html, '--col-span-default: 1 / -1'),
            'both "Зображення" and "Варіанти" must span the full width'
        );
    }

    /**
     * P-25 (docs/tasks/P-25-gallery-all-thumbs.md): the "Зображення" section
     * has no thumbnail cap at all any more — `GALLERY_THUMBNAIL_LIMIT`
     * (introduced by P-22 at 24) does not exist as a concept, not just as a
     * bigger number. Was
     * `test_the_images_section_collapses_beyond_the_limit_into_a_count`,
     * which asserted the exact opposite of what this card asks for
     * (collapsing past 24 into "ще N"); this replaces it rather than
     * tweaking it to stay green, since the old name and body described
     * behaviour this card deliberately removes. Picks a count (30) past the
     * old limit specifically to prove there is no cap left, however large —
     * none of the images here are attached to any variant, so every
     * thumbnail on the page must come from this section alone.
     */
    public function test_the_images_section_shows_every_thumbnail_no_matter_how_many_there_are(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        for ($i = 0; $i < 30; $i++) {
            $this->putDerivativeFor($this->makeImage($product));
        }
        $this->makeVariant($product, VariantCondition::New, ['article' => 'NO-OWN-IMAGES-EITHER']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertSame(30, substr_count($html, 'fi-rental-catalogue-variants__thumb"'));
        $this->assertStringNotContainsString('fi-rental-catalogue-variants__thumbs-more', $html);
        $this->assertStringNotContainsString('ще ', $html);
    }

    /**
     * P-22, "Готово, коли": a product with sixteen photos — within the old
     * `GALLERY_THUMBNAIL_LIMIT` (24), since removed by P-25 — shows every
     * one of them in the "Зображення" section with no "ще N" at all; this
     * is the exact photo count dev product 18 has (measured 2026-09-26),
     * the card's own example of "видно всі шістнадцять одним рядком, без
     * «ще N»". Unchanged by P-25: this was already true before the limit
     * was removed (16 is under 24) and stays true now that there is no
     * limit at all.
     */
    public function test_a_product_with_sixteen_images_shows_all_of_them_with_no_more_count(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        for ($i = 0; $i < 16; $i++) {
            $this->putDerivativeFor($this->makeImage($product));
        }
        $this->makeVariant($product, VariantCondition::New, ['article' => 'SIXTEEN-IMAGES']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertSame(16, substr_count($html, 'fi-rental-catalogue-variants__thumb"'));
        $this->assertStringNotContainsString('fi-rental-catalogue-variants__thumbs-more', $html);
    }

    /**
     * P-25 (docs/tasks/P-25-gallery-all-thumbs.md), "Готово, коли": "на
     * товарі 8 видно всі 28 прев'ю, двома рядами, напису «ще N» у галереї
     * немає" — dev product 8's real photo count (measured 2026-09-26). Was
     * `test_a_product_with_twenty_eight_images_shows_twenty_four_and_ще_4_opening_at_index_24`,
     * whose whole premise — 24 shown, 4 hidden behind "ще N" — is exactly
     * the behaviour this card removes; kept as the same fixture size
     * (product 8's own count) but rewritten to assert the new premise
     * rather than patched to stay green under the old one.
     */
    public function test_a_product_with_twenty_eight_images_shows_all_twenty_eight_with_no_more_count(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        for ($i = 0; $i < 28; $i++) {
            $this->putDerivativeFor($this->makeImage($product));
        }
        $this->makeVariant($product, VariantCondition::New, ['article' => 'TWENTY-EIGHT-IMAGES']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertSame(28, substr_count($html, 'fi-rental-catalogue-variants__thumb"'));
        $this->assertStringNotContainsString('fi-rental-catalogue-variants__thumbs-more', $html);
        $this->assertStringNotContainsString('ще ', $html);
    }

    /**
     * P-19 (docs/tasks/P-19-variants-block-polish.md): the thumbnail `src`
     * is the narrowest derivative that fits the image, with explicit
     * `width`/`height` from that same derivative — not the original file's
     * own dimensions.
     *
     * P-20: `thumbnail()` is shared by the variants table and the product's
     * "Зображення" section; this image is deliberately never attached to
     * the variant, so it is the gallery section that exercises it here (the
     * variant's own row shows the muted "як у товару" placeholder instead)
     * — the assertions do not care which of the two renders it, both use
     * the same presenter method.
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
     *
     * P-20: the image is now attached to the variant itself, so it renders
     * in the row (`imageAlt()`'s product+variant composition) rather than
     * only in the product-level "Зображення" section, whose `alt` is the
     * product's name alone — see the port report on why that section's
     * `alt` cannot say a variant's name.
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
        $variant->images()->attach($image->id, ['sort' => 0]);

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
     * P-19: images beyond `VariantsBlockPresenter::VARIANT_ROW_THUMBNAIL_LIMIT`
     * collapse into a "ще N" count instead of stretching the row.
     *
     * P-20: the fixture now attaches every image to the variant itself
     * (`images()->attach()`) rather than only to the product's gallery —
     * the row's image cell reads the variant's own set now, not
     * `displayImages()`'s fallback, so a fixture that never gave the
     * variant its own images would show the muted "як у товару" placeholder
     * instead of any thumbnail at all. Assertions are scoped to the
     * variant's own `<tr>` because the same photos, being in the product's
     * gallery too, also render once in the separate "Зображення" section
     * (its own limit/collapse behaviour has its own test).
     *
     * P-22: renamed to `VARIANT_ROW_THUMBNAIL_LIMIT` when the gallery
     * section got its own, wider, constant — this test is about the row's
     * column, which kept the old cap of 8.
     */
    public function test_images_beyond_the_limit_collapse_into_a_count_in_the_variant_row(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'MANY-IMAGES']);
        for ($i = 0; $i < VariantsBlockPresenter::VARIANT_ROW_THUMBNAIL_LIMIT + 3; $i++) {
            $image = $this->makeImage($product);
            $this->putDerivativeFor($image);
            $variant->images()->attach($image->id, ['sort' => $i]);
        }

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $row = $this->rowFor($response->getContent(), 'MANY-IMAGES');
        // Derived from the constant, not repeated as a literal: P-19's review
        // moved it from 6 to 8, and a hard-coded count would have had to be
        // guessed at again.
        $this->assertSame(
            VariantsBlockPresenter::VARIANT_ROW_THUMBNAIL_LIMIT,
            substr_count($row, 'fi-rental-catalogue-variants__thumb"')
        );
        $this->assertStringContainsString('ще 3', $row);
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

    /**
     * P-20 (docs/tasks/P-20-variants-block-layout.md): product 8's actual
     * "Нові" group shows "Цвет: BIEGE, Состояние: новый" — the state here
     * is only *part* of the name, so only that part is stripped; the rest
     * must stay, unlike the previous test's "Б/У" (the *whole* name, which
     * still reduces to a dash).
     */
    public function test_variant_column_strips_only_the_state_fragment_when_the_name_has_more_than_state(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'COLOR-AND-STATE']);
        CatalogueVariantTranslation::create([
            'catalogue_product_variant_id' => $variant->id,
            'locale' => 'ru',
            'name' => 'Цвет: BIEGE, Состояние: новый',
        ]);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $row = $this->rowFor($response->getContent(), 'COLOR-AND-STATE');
        $this->assertStringContainsString('<td class="fi-rental-catalogue-variants__cell--name">Цвет: BIEGE</td>', $row);
        $this->assertStringNotContainsString('Состояние', $row);
        $this->assertStringNotContainsString('новый', $row);
    }

    /**
     * P-20, found on review against the real 664 variants: stripping the
     * state fragment used to trim brackets off the ends of the result too,
     * which mangled 65 of the 504 labels on dev (2026-09-26) — including
     * names with no state in them at all, where nothing should have changed.
     * The brackets belong to the name; only separators left dangling by the
     * strip itself may go.
     */
    public function test_variant_column_keeps_brackets_that_belong_to_the_name(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'BRACKETS']);
        CatalogueVariantTranslation::create([
            'catalogue_product_variant_id' => $variant->id,
            'locale' => 'ru',
            'name' => 'Размер XS Цвет 9090 (черный)',
        ]);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $row = $this->rowFor($response->getContent(), 'BRACKETS');
        $this->assertStringContainsString(
            '<td class="fi-rental-catalogue-variants__cell--name">Размер XS Цвет 9090 (черный)</td>',
            $row
        );
    }

    /**
     * P-20: a state word taken out of the middle of a name leaves two
     * spaces behind it ("Палатка новая Tramp" → "Палатка  Tramp").
     */
    public function test_variant_column_does_not_leave_a_double_space_where_the_state_word_was(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'MID-STATE']);
        CatalogueVariantTranslation::create([
            'catalogue_product_variant_id' => $variant->id,
            'locale' => 'ru',
            'name' => 'Палатка новая Tramp SPUTNIK',
        ]);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $row = $this->rowFor($response->getContent(), 'MID-STATE');
        $this->assertStringContainsString(
            '<td class="fi-rental-catalogue-variants__cell--name">Палатка Tramp SPUTNIK</td>',
            $row
        );
    }

    /**
     * The variants table's `<tr>` holding `$needle` — looked up from the
     * table itself, never from the start of the document. Filament's
     * Livewire snapshot near the top of the page serialises the record
     * with its appended `price`/`article`, and since P-36 /
     * ADR 0023 `article` is the б/в variant's article whether or not that
     * variant has a price: an article searched for over the whole `$html`
     * can therefore match that JSON first and return some unrelated `<tr>`
     * from above the table. Anchoring on the table's own class keeps the
     * needle and the row in the same place.
     */
    private function rowFor(string $html, string $needle): string
    {
        $table = strpos($html, 'fi-rental-catalogue-variants__table');
        $this->assertNotFalse($table, 'the variants table must be rendered before a row can be looked up in it');

        $found = strpos($html, $needle, $table);
        $this->assertNotFalse($found, "no variants row holds {$needle}");

        $start = strrpos(substr($html, 0, $found), '<tr>');
        $end = strpos($html, '</tr>', $found);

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

    /**
     * P-20: the previous fixture ('Хаки, новый' / 'Хакі, новий') collided
     * with the "Варіант" column's state-stripping (this card's point 2) —
     * both names are entirely a colour plus the "new" state word, and after
     * P-20 the state word is stripped from either, leaving them
     * indistinguishable ("Хаки" vs "Хакі" either way) for a test that is
     * actually about ru-over-uk preference, not about stripping. Renamed to
     * two names that share nothing with the state vocabulary at all.
     */
    public function test_a_variant_name_is_composed_from_its_russian_translation_falling_back_to_ukrainian(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'COLOURED']);
        CatalogueVariantTranslation::create(['catalogue_product_variant_id' => $variant->id, 'locale' => 'ru', 'name' => 'Оливковый']);
        CatalogueVariantTranslation::create(['catalogue_product_variant_id' => $variant->id, 'locale' => 'uk', 'name' => 'Хакі']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $this->assertStringContainsString('Оливковый', $response->getContent());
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

        // P-249: the user now holds a role, so the first request of the process reads its powers once (a bare
        // flag cost nothing); one throwaway request puts both measured ones in the steady state.
        $this->actingAs($user)->get($this->editUrl($small))->assertOk();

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

    /**
     * P-21 (docs/tasks/P-21-image-viewer.md): a click on a thumbnail opens
     * the same image full-size. Each thumbnail carries its own list index
     * in an `open(i)` click handler — asserted here for the first two and
     * the very last thumbnail of the product's own gallery.
     *
     * P-26 (docs/tasks/P-26-viewer-focus.md): the handler also passes
     * `$event` now, so `open()` can remember which element to return focus
     * to on close — the regexes below match `open(N, $event)`, not the
     * bare `open(N)` P-21 left behind.
     *
     * P-25 (docs/tasks/P-25-gallery-all-thumbs.md): was
     * `test_gallery_thumbnails_and_the_more_count_open_the_viewer_at_the_right_index`,
     * which asserted a "ще N" entry point opening at `GALLERY_THUMBNAIL_LIMIT`
     * — that path no longer exists for the gallery section at all (P-25
     * removed its limit outright), so the premise this test's old name and
     * body described is gone, not merely renumbered. Rewritten to assert
     * every thumbnail, including one past the old limit of 24, opens at its
     * own plain index — proving there is no cap left to hit, rather than
     * proving what the removed cap does.
     */
    public function test_gallery_thumbnails_open_the_viewer_at_their_own_index_even_past_the_old_limit(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $count = VariantsBlockPresenter::VARIANT_ROW_THUMBNAIL_LIMIT + 20;
        for ($i = 0; $i < $count; $i++) {
            $this->putDerivativeFor($this->makeImage($product));
        }
        // Deliberately not attached to any variant — this keeps every
        // thumbnail on the page scoped to the "Зображення" section alone.
        $this->makeVariant($product, VariantCondition::New, ['article' => 'OPEN-INDEX']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertMatchesRegularExpression(
            '/<img[^>]*class="fi-rental-catalogue-variants__thumb"[^>]*x-on:click="open\(0, \$event\)"/',
            $html,
            'the first thumbnail must open the viewer at index 0'
        );
        $this->assertMatchesRegularExpression(
            '/<img[^>]*class="fi-rental-catalogue-variants__thumb"[^>]*x-on:click="open\(1, \$event\)"/',
            $html,
            'the second thumbnail must open the viewer at index 1'
        );
        $lastIndex = $count - 1;
        $this->assertMatchesRegularExpression(
            '/<img[^>]*class="fi-rental-catalogue-variants__thumb"[^>]*x-on:click="open\('.$lastIndex.', \$event\)"/',
            $html,
            "the last thumbnail (past the old GALLERY_THUMBNAIL_LIMIT of 24) must still open at its own index, {$lastIndex}"
        );
        $this->assertStringNotContainsString('fi-rental-catalogue-variants__thumbs-more', $html);
    }

    /**
     * P-21: ←/→ must page within the gallery the viewer was opened from, so
     * the Alpine list handed to a variant row's own image cell must be that
     * variant's own images — not the product's full gallery, and not just
     * the visible `VARIANT_ROW_THUMBNAIL_LIMIT` slice (needed for "ще N" to
     * reach the hidden ones too). Checked here by asserting the row's own
     * "ще N" opens at `VARIANT_ROW_THUMBNAIL_LIMIT` scoped to that row, and
     * that the row carries its own full-length image list separate from the
     * page's other galleries.
     *
     * P-22: uses `VARIANT_ROW_THUMBNAIL_LIMIT` now — this test is about the
     * variant row's own column, not the "Зображення" section.
     *
     * P-25 (docs/tasks/P-25-gallery-all-thumbs.md): "ще N" no longer exists
     * for the gallery section (see the test above), only here — this is now
     * the only place in this file that exercises a "ще N" click opening the
     * viewer.
     */
    public function test_variant_row_more_count_opens_the_viewer_at_the_first_hidden_index_within_the_row(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'ROW-OPEN-INDEX']);
        for ($i = 0; $i < VariantsBlockPresenter::VARIANT_ROW_THUMBNAIL_LIMIT + 3; $i++) {
            $image = $this->makeImage($product);
            $this->putDerivativeFor($image);
            $variant->images()->attach($image->id, ['sort' => $i]);
        }

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $row = $this->rowFor($response->getContent(), 'ROW-OPEN-INDEX');

        $this->assertMatchesRegularExpression(
            '/class="fi-rental-catalogue-variants__thumbs-more"\s+tabindex="-1"\s+x-on:click="open\('.VariantsBlockPresenter::VARIANT_ROW_THUMBNAIL_LIMIT.', \$event\)"/',
            $row,
            '"ще N" in a variant row must open the viewer on that row\'s own first hidden image'
        );
    }

    /**
     * P-21: Esc, a click outside the image and the close button must all
     * close the viewer; ←/→ must page within the same gallery. Alpine wires
     * these up declaratively in the markup — this asserts the directives
     * are actually present rather than trusting the template by eye, since
     * nothing server-side exercises client-side key/click handling.
     */
    public function test_the_viewer_wires_up_escape_outside_click_close_button_and_arrow_keys(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->putDerivativeFor($this->makeImage($product));
        $this->makeVariant($product, VariantCondition::New, ['article' => 'VIEWER-CONTROLS']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('x-on:keydown.window.escape="close()"', $html);
        $this->assertStringContainsString('x-on:click.self="close()"', $html);
        $this->assertStringContainsString('fi-rental-catalogue-variants__viewer-close', $html);
        $this->assertStringContainsString('x-on:click="close()"', $html);

        // Reported 2026-09-26: ←/→ over a viewer holding one image drew dark
        // bands. `prev()`/`next()` were right to do nothing there — the
        // scrolling the keys *also* did was the problem, so both handlers now
        // run only while the viewer is open and swallow the key when it is.
        foreach (['arrow-left' => 'prev()', 'arrow-right' => 'next()'] as $key => $call) {
            $this->assertStringContainsString(
                'x-on:keydown.window.'.$key.'="if (index !== null) { $event.preventDefault(); '.$call.' }"',
                $html,
                "{$key} must be swallowed and acted on only while the viewer is open"
            );
        }

        // The overlay is teleported out of the variants table's `<td>`: a
        // transformed or contained ancestor would otherwise become the
        // containing block for its `position: fixed`, and the dark canvas
        // would cover a strip of the page instead of the page.
        $this->assertStringContainsString('x-teleport="body"', $html);
    }

    /**
     * P-26 (docs/tasks/P-26-viewer-focus.md): the four-point modal focus
     * contract, checked on the markup Alpine reads — an HTTP test cannot
     * observe runtime focus in a browser, so this asserts the pieces that
     * make the contract possible: a stable reference to the dialog's own
     * root (`dialogEl`, captured via `x-init` — point 1's `$nextTick`
     * focus-the-close-button needs this to find the button), the
     * inert-everything-else lock/unlock pair built from
     * `document.body.children` rather than a hand-picked selector (point 2 —
     * see the partial's own docblock for why `main` alone is not enough:
     * this panel's topbar and sidebar are siblings of `main`, not
     * descendants, measured against a rendered page 2026-09-27), and
     * `tabindex="-1"` on the thumbnail/`"ще N"` trigger so `close()`'s
     * `.focus()` on it is not a silent no-op (point 3 — plain `<img>`/`<span>`
     * are not focusable by default).
     */
    public function test_the_viewer_wires_up_the_modal_focus_contract(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->putDerivativeFor($this->makeImage($product));
        $this->makeVariant($product, VariantCondition::New, ['article' => 'FOCUS-CONTRACT']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        // Point 1: a stable handle on the dialog's own root, captured once
        // at boot, and used to find the close button to focus after
        // `open()` writes `index`.
        $this->assertStringContainsString('x-init="dialogEl = $el"', $html);
        $this->assertStringContainsString(
            "this.dialogEl?.querySelector('.fi-rental-catalogue-variants__viewer-close')?.focus()",
            $html
        );

        // Point 2: every other top-level element under <body> — not just
        // `main` — is inerted while this dialog is open, and restored on
        // close. Built from `document.body.children`, not a fixed selector
        // list, so a Filament layout change (or the panel enabling a
        // top-navigation mode) cannot silently reopen the gap between
        // "inert `main`" and "inert everything that is not this dialog".
        // P-28 (docs/tasks/P-28-gallery-editing.md): `!el.inert` was added on
        // top of P-26's own filter — `unlockBackground()` restores only what
        // `lockBackground()` itself made inert, never a sibling that was
        // already inert before this dialog opened.
        $this->assertStringContainsString(
            'this.inertSiblings = Array.from(document.body.children).filter((el) => el !== this.dialogEl && !el.inert);',
            $html
        );
        $this->assertStringContainsString('this.inertSiblings.forEach((el) => { el.inert = true });', $html);
        $this->assertStringContainsString('this.inertSiblings.forEach((el) => { el.inert = false });', $html);

        // Point 3: the trigger is remembered (as `$event.currentTarget`,
        // passed by every open() call site) and is focusable enough to
        // actually receive focus back.
        $this->assertStringContainsString('this.triggerEl = event?.currentTarget ?? null;', $html);
        $this->assertStringContainsString('this.triggerEl?.focus();', $html);
        $this->assertMatchesRegularExpression(
            '/<img[^>]*class="fi-rental-catalogue-variants__thumb"[^>]*tabindex="-1"/',
            $html,
            'a thumbnail must be programmatically focusable so close() can return focus to it'
        );

        // Ordering the card warned about: unlockBackground() must run
        // before the trigger is refocused, not after — an inert element
        // (main, while locked) cannot receive focus.
        $unlockPos = strpos($html, 'this.unlockBackground();');
        $refocusPos = strpos($html, 'this.triggerEl?.focus();');
        $this->assertNotFalse($unlockPos);
        $this->assertNotFalse($refocusPos);
        $this->assertGreaterThan($unlockPos, $refocusPos, 'unlockBackground() must run (and appear in source) before the trigger element is refocused');
    }

    /**
     * docs/tasks/P-38-viewer-markup-broken.md: the string-contains tests above
     * check the page's CONTENT and stayed green while a `"` inside a `//`
     * comment in the `x-data="…"` attribute closed the attribute early, the
     * `>` of an arrow function closed the tag, and the rest of the Alpine
     * expression landed on the page as visible text (killing the whole
     * component). This one checks STRUCTURE: parse the rendered page and
     * require that no text node carries the viewer's Alpine identifiers, and
     * that the `x-data` attribute survived whole. Correctly closed attributes
     * are never text nodes, so it passes only when the markup is intact.
     *
     * `<script>`, `<style>` and `<textarea>` are skipped: their bodies are
     * legitimately text (Filament ships inline JS). libxml chokes on HTML5 and
     * custom tags, hence `libxml_use_internal_errors` rather than a weaker check.
     */
    public function test_no_alpine_expression_leaks_into_the_page_as_text(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->putDerivativeFor($this->makeImage($product));
        $this->makeVariant($product, VariantCondition::New, ['article' => 'MARKUP-INTACT']);

        $html = $this->actingAs($user)->get($this->editUrl($product))->assertOk()->getContent();

        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($dom);
        $leaks = [];
        foreach ($xpath->query('//text()[not(ancestor::script or ancestor::style or ancestor::textarea)]') as $node) {
            if (preg_match('/inertSiblings|lockBackground|unlockBackground|dialogEl|triggerEl/', $node->nodeValue)) {
                $leaks[] = trim(mb_substr($node->nodeValue, 0, 120));
            }
        }
        $this->assertSame([], $leaks, 'Alpine expression leaked into the page as visible text (broken attribute quoting)');

        // The attribute itself must have come through whole, not truncated.
        $wrap = $xpath->query('//div[contains(@class, "fi-rental-catalogue-variants__thumbs-wrap")]')->item(0);
        $this->assertNotNull($wrap, 'the viewer wrapper must exist');
        $xData = trim($wrap->getAttribute('x-data'));
        $this->assertStringContainsString('unlockBackground()', $xData);
        $this->assertStringEndsWith('}', $xData, 'x-data must end with its closing brace');
        $this->assertSame(substr_count($xData, '{'), substr_count($xData, '}'), 'x-data braces must balance');
    }

    /**
     * P-26: obvious but cheap and worth pinning down as a regression guard —
     * the fix is the focus contract, never suppressing the outline itself.
     * Scans every stylesheet the panel actually registers
     * (`AppServiceProvider::ADMIN_STYLESHEETS`), not just this block's own
     * file, since "ніде" in the card's own wording is panel-wide.
     */
    public function test_none_of_our_admin_stylesheets_disable_the_focus_outline(): void
    {
        $files = [
            'css/filament/admin-base.css',
            'css/filament/rental/catalogue-tree.css',
            'css/filament/rental/catalogue-variants.css',
            // P-28 (docs/tasks/P-28-gallery-editing.md): the gallery-editing
            // controls' own file — "ніде" in the card's own wording is
            // panel-wide, not just the files that existed before it.
            'css/filament/rental/catalogue-gallery-editing.css',
        ];

        foreach ($files as $file) {
            $path = resource_path($file);
            $this->assertFileExists($path);
            $css = file_get_contents($path);
            $this->assertDoesNotMatchRegularExpression(
                '/outline\s*:\s*none/i',
                $css,
                "{$file} must not disable the focus outline"
            );
            $this->assertDoesNotMatchRegularExpression(
                '/outline\s*:\s*0\b/i',
                $css,
                "{$file} must not disable the focus outline via outline: 0"
            );
        }
    }

    /**
     * P-21: the viewer shows the ORIGINAL file, not the thumbnail's
     * derivative — a derivative is never wider than the original, and for
     * most of the real gallery (670 of 1220, measured 2026-09-26) it is
     * narrower. Checked here by asserting the Alpine data payload carries
     * the original's own URL and dimensions, distinct from the derivative
     * `src` the `<img>` tag itself uses.
     */
    public function test_the_viewer_data_carries_the_original_not_the_derivative(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $image = $this->makeImage($product); // width 2000, height 1500, size 123456
        $this->putDerivativeFor($image);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'VIEWER-ORIGINAL']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $viewerImages = $this->extractViewerImages($html);
        $this->assertCount(1, $viewerImages);
        $this->assertSame(Storage::disk('public')->url($image->path), $viewerImages[0]['src']);
        $this->assertSame(2000, $viewerImages[0]['width']);
        $this->assertSame(1500, $viewerImages[0]['height']);
        // Ukrainian units, comma separator: the panel's interface language
        // is uk/ru (CLAUDE.md), and Number::fileSize() only says "120.6 KB".
        $this->assertSame('120,6 КБ', $viewerImages[0]['sizeLabel']);
        $this->assertFalse($viewerImages[0]['isDerivative']);
    }

    /**
     * P-25 (docs/tasks/P-25-gallery-all-thumbs.md): the viewer's `<img>`
     * itself must bind `width`/`height` from the same `images[index]` data
     * the caption already reads — without a known box size, the moment
     * between `:src` changing (←/→) and the new image decoding leaves the
     * overlay's own `rgba(0,0,0,0.75)` canvas showing through, seen as dark
     * vertical bars. Asserted on the markup, not by measuring a rendered
     * page — nothing server-side can observe paging or decode timing.
     */
    public function test_the_viewer_image_binds_width_and_height_from_the_same_data_as_the_caption(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->putDerivativeFor($this->makeImage($product));
        $this->makeVariant($product, VariantCondition::New, ['article' => 'VIEWER-DIMENSIONS']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertMatchesRegularExpression(
            '/<img\s+:src="images\[index\]\.src"\s+:alt="images\[index\]\.alt"\s+:width="images\[index\]\.width"\s+:height="images\[index\]\.height"/',
            $html,
            'the viewer <img> must bind width and height, same data source as the caption'
        );
    }

    /**
     * P-25: the schema has `width`/`height` nullable on `catalogue_images`
     * (dev has all 1 220 filled today, but the code must not assume that
     * stays true) — Alpine's `x-bind` removes an attribute outright when
     * its value is `null`, so a row with no stored dimensions must not
     * render as `width=""`/`height=""`. This only exercises the *markup*
     * (the binding itself, present regardless of data) plus the payload
     * carrying an actual `null` — Alpine's removal of the attribute at
     * runtime is not something a server-rendered HTTP test can observe.
     */
    public function test_the_viewer_payload_carries_null_dimensions_for_a_row_without_stored_size(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $image = CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => "catalogue/{$product->id}/no-dimensions.jpg",
            'original_filename' => 'no-dimensions.jpg',
            'ext' => 'jpg',
            'width' => null,
            'height' => null,
            'size' => 4096,
            'sort' => 0,
        ]);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'NO-DIMENSIONS']);
        $product->images()->save($image);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $viewerImages = $this->extractViewerImages($html);
        $this->assertCount(1, $viewerImages);
        $this->assertNull($viewerImages[0]['width']);
        $this->assertNull($viewerImages[0]['height']);
    }

    /**
     * P-21, "Рішення після ревʼю": the overlay is `display: flex` in the
     * stylesheet and Alpine only writes its inline `display: none` once it
     * has booted, so without `x-cloak` every product card with photos shows
     * a full-screen translucent sheet until then. The attribute is inert on
     * its own — `[x-cloak] { display: none !important }` lives in
     * `resources/css/filament/admin-base.css`, whose registration
     * `AdminStylesheetVersionTest` covers.
     */
    public function test_the_viewer_overlay_is_cloaked_until_alpine_boots(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->putDerivativeFor($this->makeImage($product));
        $this->makeVariant($product, VariantCondition::New, ['article' => 'CLOAK']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $overlay = strstr($html, 'fi-rental-catalogue-variants__viewer"');
        $this->assertNotFalse($overlay, 'the viewer overlay must be rendered');

        $openingTag = strrpos(substr($html, 0, strpos($html, 'fi-rental-catalogue-variants__viewer"')), '<div');
        $this->assertStringContainsString(
            'x-cloak',
            substr($html, $openingTag, strpos($html, 'fi-rental-catalogue-variants__viewer"') - $openingTag),
            'the overlay must carry x-cloak, or it is visible until Alpine boots'
        );
    }

    /**
     * P-21, "Що підписати під знімком": for `source = 'derivative'` rows —
     * 514 of 1220 on dev, measured 2026-09-26 — the caption must carry a
     * marker that the original is lost and this is a legacy-cached copy.
     * Checked via the Alpine data payload's `isDerivative` flag, which the
     * template gates the note's visibility on.
     */
    public function test_the_viewer_data_flags_derivative_sourced_images(): void
    {
        Storage::fake('public');
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $image = CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => "catalogue/{$product->id}/from-cache.jpg",
            'original_filename' => 'from-cache.jpg',
            'ext' => 'jpg',
            'width' => 532,
            'height' => 313,
            'size' => 38723,
            'sort' => 0,
            'source' => CatalogueImage::SOURCE_DERIVATIVE,
        ]);
        $this->putDerivativeFor($image);
        $this->makeVariant($product, VariantCondition::New, ['article' => 'VIEWER-DERIVATIVE-SOURCE']);
        $product->images()->save($image);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();

        $viewerImages = $this->extractViewerImages($html);
        $this->assertCount(1, $viewerImages);
        $this->assertTrue($viewerImages[0]['isDerivative']);
        $this->assertStringContainsString('Копія зі старого сайту — оригінал утрачено', $html);
    }

    /**
     * P-21: decodes the Alpine `images: JSON.parse('...')` payload embedded
     * in the "Зображення"/variant-row markup (`Illuminate\Support\Js::from()`
     * escapes `"` as `\u0022` and `/` as `\/` so the JSON text can sit
     * inside a double-quoted HTML attribute) back into a plain PHP array,
     * so tests assert on the actual data Alpine will page through rather
     * than guessing at Blade/Js's exact escaping in a string comparison.
     *
     * @return array<int, array{src: string, alt: string, width: ?int, height: ?int, sizeLabel: ?string, isDerivative: bool}>
     */
    private function extractViewerImages(string $html): array
    {
        // Scoped to *this* partial's own `x-data`, not just any
        // `JSON.parse(...)` on the page — Livewire's own bootstrap data
        // uses the same `JSON.parse('...')` shape elsewhere in the response.
        $this->assertMatchesRegularExpression("/images:\\s*JSON\\.parse\\('(.*?)'\\)/", $html, 'expected the viewer\'s images: JSON.parse(...) payload in the page');
        preg_match("/images:\\s*JSON\\.parse\\('(.*?)'\\)/", $html, $matches);

        // `Illuminate\Support\Js::from()` (docs of `Js::convertJsonToJavaScriptExpression()`)
        // builds `JSON.parse('...')` by JSON-encoding the *already JSON-encoded*
        // string a second time — the same thing `JSON.parse('...')` undoes at
        // runtime by first parsing the outer single-quoted JS string literal
        // (`$matches[1]` is exactly that string's content, and PHP's own
        // `json_decode()` of it in real double quotes performs the identical
        // unescaping a JS engine would) and only then parsing the JSON text
        // that yields.
        $innerJson = json_decode('"'.$matches[1].'"', flags: JSON_THROW_ON_ERROR);

        return json_decode($innerJson, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * P-21, "Готово, коли": a product with no images anywhere (no gallery,
     * no variant with its own set) must open without a viewer and without
     * crashing — the empty state is the plain "У товару немає зображень."
     * message this block already had before P-21, and no Alpine viewer
     * markup is emitted at all when there is nothing to page through.
     */
    public function test_a_product_with_no_images_anywhere_has_no_viewer_and_does_not_crash(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::New, ['article' => 'NO-IMAGES-AT-ALL']);

        $response = $this->actingAs($user)->get($this->editUrl($product));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('У товару немає зображень.', $html);
        $this->assertStringNotContainsString('fi-rental-catalogue-variants__viewer', $html);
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
