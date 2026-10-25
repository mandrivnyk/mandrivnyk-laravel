<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\LegacyCategoryImageRepository;
use App\Modules\Rental\Etl\RepairServiceCategory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * P-462: the scope of `shop_wmimageincat_images` is the rental tree plus ONE named legacy category,
 * the twin of the hand-made repair category. Exercised on an in-memory SQLite stand-in for
 * `legacy_prokat`, never the real legacy database.
 */
class LegacyCategoryImageScopeTest extends TestCase
{
    public function test_the_scope_is_the_rental_tree_plus_the_repair_twin_and_nothing_else(): void
    {
        config(['database.connections.legacy_prokat' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('legacy_prokat');
        Schema::connection('legacy_prokat')->create('shop_wmimageincat_images', function (Blueprint $t) {
            $t->integer('id');
            $t->integer('category_id');
            $t->string('type_image')->default('image');
            $t->string('file_name');
            $t->string('ext');
            $t->integer('width');
            $t->integer('height');
            $t->integer('size');
        });
        foreach ([[1, 63], [2, RepairServiceCategory::LEGACY_ID], [3, 99]] as [$id, $category]) {
            DB::connection('legacy_prokat')->table('shop_wmimageincat_images')->insert([
                'id' => $id, 'category_id' => $category, 'file_name' => "{$id}.jpg", 'ext' => 'jpg', 'width' => 1, 'height' => 1, 'size' => 1,
            ]);
        }
        $catalogue = (new FakeLegacyCatalogueSource)->addCategory(63, 0, 'rental-root', true);

        $repository = new LegacyCategoryImageRepository($catalogue);

        $this->assertSame([1, 2], $repository->rows()->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(3, $repository->totalRows());
    }
}
