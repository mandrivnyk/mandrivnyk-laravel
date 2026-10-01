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
        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_001]])->assertSuccessful();
        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_001]])->assertSuccessful();

        $this->assertSame(1, CatalogueImageRemoval::where('legacy_id', 8_200_001)->count());
        $this->assertNull(CatalogueImageRemoval::where('legacy_id', 8_200_001)->value('removed_by'));
    }

    public function test_it_records_the_actor_by_email(): void
    {
        $user = User::forceCreate(['name' => 'P52', 'email' => 'p52-b@example.test', 'password' => 'x']);

        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_002], '--by' => 'p52-b@example.test'])->assertSuccessful();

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

        $this->artisan('rental:catalogue:images:mark-removed', ['legacy_id' => [8_200_003]])->assertFailed();

        $this->assertSame(0, CatalogueImageRemoval::count());
    }
}
