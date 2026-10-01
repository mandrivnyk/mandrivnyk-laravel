<?php

namespace Tests\Feature\Rental\Console;

use App\Models\User;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P-52: the operator step that records a photo removed before the trace existed.
 */
class ImagesMarkRemovedCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_records_the_trace_and_is_idempotent(): void
    {
        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_001], '--source' => 'product'])->assertSuccessful();
        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_001], '--source' => 'product'])->assertSuccessful();

        $this->assertSame(1, CatalogueImageRemoval::where('legacy_id', 8_200_001)->count());
        $this->assertNull(CatalogueImageRemoval::where('legacy_id', 8_200_001)->value('removed_by'));
    }

    public function test_it_records_the_actor_by_email(): void
    {
        $user = User::forceCreate(['name' => 'P52', 'email' => 'p52-b@example.test', 'password' => 'x']);

        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_002], '--source' => 'product', '--by' => 'p52-b@example.test'])->assertSuccessful();

        $this->assertSame($user->id, CatalogueImageRemoval::where('legacy_id', 8_200_002)->value('removed_by'));
    }

    public function test_it_refuses_a_legacy_id_that_still_has_a_live_row(): void
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id, 'slug' => 'p52', 'is_rentable' => true, 'max_quantity' => 1, 'servicing_days' => 0,
        ]);
        CatalogueImage::create([
            'catalogue_product_id' => $product->id, 'path' => 'x.jpg', 'original_filename' => 'x.jpg', 'ext' => 'jpg',
            'sort' => 0, 'source' => 'original', 'legacy_id' => 8_200_003,
        ]);

        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_003], '--source' => 'product'])->assertFailed();

        $this->assertSame(0, CatalogueImageRemoval::count());
    }

    public function test_it_refuses_to_run_without_a_source_or_with_an_unknown_one(): void
    {
        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_004]])->assertFailed();
        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_004], '--source' => 'banner'])->assertFailed();

        $this->assertSame(0, CatalogueImageRemoval::count());
    }

    public function test_the_source_it_is_given_is_the_source_it_writes(): void
    {
        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_005], '--source' => 'category'])->assertSuccessful();

        $this->assertSame('category', CatalogueImageRemoval::where('legacy_id', 8_200_005)->firstOrFail()->source->value);
    }
}
