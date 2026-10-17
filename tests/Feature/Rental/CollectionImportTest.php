<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Etl\CollectionImporter;
use App\Modules\Rental\Etl\CollectionReconciler;
use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueCollectionProduct;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductRelation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\Rental\FakeLegacyCollectionSource;
use Tests\TestCase;

/** P-309: transformation rules against fixtures; no real legacy connection. */
class CollectionImportTest extends TestCase
{
    use RefreshDatabase;

    private function product(int $legacyId, bool $published = true): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => "p{$legacyId}", 'is_rentable' => true, 'servicing_days' => 1]);
        $p->forceFill(['legacy_id' => $legacyId, 'is_published' => $published])->save();

        return $p;
    }

    private function fixture(): FakeLegacyCollectionSource
    {
        foreach ([1, 2, 3] as $i) {
            $this->product($i);
        }
        $this->product(4, false);

        $s = new FakeLegacyCollectionSource;
        foreach ([1, 2, 3, 4, 501] as $i) {
            $i === 501 ? null : $s->product($i, $i === 4 ? 0 : 1);
        }

        return $s->set('promo', 'Промо', 2)->set('123', 'Б/У снаряжение')
            ->member('promo', 1, 5)->member('promo', 2, 6)->member('123', 2, 1)->member('123', 4, 2)
            ->member('', 3)->member('', 1)
            ->link(1, 'cross_selling', 2)->link(2, 'upselling', 4)->link(501, 'upselling', 3);
    }

    public function test_collections_entries_and_directed_relations_come_across(): void
    {
        $summary = (new CollectionImporter($this->fixture()))->import();

        $this->assertSame(2, $summary->collections);
        $this->assertSame(4, $summary->entries);
        $this->assertSame(2, $summary->noSet);
        $this->assertSame(2, $summary->relations);
        $this->assertSame(['501:upselling:3 (source not in our catalogue)'], $summary->relationsSkipped);

        $promo = CatalogueCollection::where('legacy_id', 'promo')->first();
        $this->assertSame('promo', $promo->slug);
        $this->assertSame(2, $promo->sort);
        $this->assertSame(['Промо'], $promo->translations->where('locale', 'ru')->pluck('name')->all());
        $this->assertSame(0, $promo->translations->where('locale', 'uk')->count());
        $this->assertSame([5, 6], $promo->entries->pluck('sort')->all());
        $this->assertSame('Б/У снаряжение', CatalogueCollection::where('legacy_id', '123')->first()->translations->first()->name);

        $this->assertSame(['cross', 'up'], CatalogueProductRelation::orderBy('id')->pluck('kind')->all());
        $this->assertSame(0, DB::table('catalogue_product_relations as a')->join('catalogue_product_relations as b', function ($j) {
            $j->on('a.catalogue_product_id', '=', 'b.related_product_id')->on('a.related_product_id', '=', 'b.catalogue_product_id');
        })->count(), 'no mirror row is written');
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $source = $this->fixture();
        (new CollectionImporter($source))->import();
        $before = $this->checksum();

        $second = (new CollectionImporter($source))->import();

        $this->assertSame($before, $this->checksum());
        $this->assertSame(0, $second->collectionsCreated + $second->entriesCreated + $second->relationsCreated);
        $this->assertSame(0, $second->collectionsUpdated + $second->entriesUpdated + $second->relationsUpdated);
        $this->assertSame(4, $second->entriesUnchanged);
        $this->assertSame(2, $second->relationsUnchanged);
        $this->assertSame(0, $second->pruned);
    }

    public function test_a_row_gone_from_legacy_is_pruned_and_a_hand_made_one_stays(): void
    {
        $source = $this->fixture();
        (new CollectionImporter($source))->import();
        $own = CatalogueCollection::create(['slug' => 'own']);
        $source->related = array_slice($source->related, 1);

        $s = (new CollectionImporter($source))->import();

        $this->assertSame(1, $s->pruned);
        $this->assertSame(1, CatalogueProductRelation::count());
        $this->assertTrue(CatalogueCollection::where('id', $own->id)->exists());
    }

    public function test_an_unknown_type_or_set_stops_the_run_naming_the_row(): void
    {
        $source = $this->fixture()->link(1, 'bundle', 3)->member('ghost', 3);

        try {
            (new CollectionImporter($source))->import();
            $this->fail('expected a stop');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ghost:3', $e->getMessage());
            $this->assertStringContainsString('1:bundle:3', $e->getMessage());
        }
        $this->assertSame(0, CatalogueCollection::count());
    }

    public function test_the_reconciler_counts_what_the_fixture_has_and_turns_red_on_a_missing_row(): void
    {
        $source = $this->fixture();
        (new CollectionImporter($source))->import();

        $report = (new CollectionReconciler($source))->run();
        $text = implode("\n", $report->lines);
        $this->assertStringContainsString('[OK] catalogue_collections (COUNT): legacy=2 app=2', $text);
        $this->assertStringContainsString('[OK] входження, чий товар у нас є (COUNT): legacy=4 app=4', $text);
        $this->assertStringContainsString('[OK] звʼязків на неопублікований товар у нас (легасі = ми): legacy=1 app=1', $text);

        CatalogueCollectionProduct::query()->first()->delete();
        $this->assertFalse((new CollectionReconciler($source))->run()->ok);
    }

    private function checksum(): string
    {
        $parts = [];
        $parts[] = DB::table('catalogue_collections')->orderBy('id')->get(['id', 'legacy_id', 'slug', 'sort', 'created_at', 'updated_at'])->toJson();
        $parts[] = DB::table('catalogue_collection_translations')->orderBy('id')->get(['id', 'catalogue_collection_id', 'locale', 'name'])->toJson();
        $parts[] = DB::table('catalogue_collection_products')->orderBy('id')->get(['id', 'catalogue_collection_id', 'catalogue_product_id', 'sort', 'legacy_id'])->toJson();
        $parts[] = DB::table('catalogue_product_relations')->orderBy('id')->get(['id', 'catalogue_product_id', 'related_product_id', 'kind', 'legacy_id'])->toJson();

        return md5(implode('|', $parts));
    }
}
